# Paritas Fixtures dan Portal

Analisis pada `1e968b8`. Matriks mencakup 87 registrasi Fixtures dari 10 file route, termasuk semua pilihan pada empat route dengan parameter `{action}`. Tautan tes menunjukkan perilaku yang teramati di masing-masing profil. Persetujuan pensiun membutuhkan bukti pada level skenario, termasuk jalur penolakan dan efek data.

[Fixtures](../app/Http/Middleware/RequireLocalPortalFixture.php) berjalan pada profil Testing dengan opt-in eksplisit. [Portal](../app/Http/Middleware/RequireLocalDevelopmentProfile.php) memakai profil development loopback, sesi database, dan daftar nama route yang terbatas untuk opt-in MySQL. Kedua profil terdaftar melalui [routes/web.php](../routes/web.php) dengan middleware web. Perbedaan identitas, CSRF, izin objek, payload, dan penyimpanan berlaku saat memindahkan cakupan. Route Portal dalam matriks adalah kandidat pengganti perilaku. Nama URL dan format respons mengikuti kontrak masing-masing.

Dalam tabel, `GET` menyertakan `HEAD` implisit. Untuk route Portal, gunakan awalan `/api/portal` pada semua path tujuan.

## Auth, Account, dan Home

**Route dan tes** · [Fixtures Auth](../routes/fixtures/auth.php), [Portal Auth](../routes/portal/auth.php), [Account](../routes/portal/account.php). Bukti Fixtures: [DoranLoginTest](../tests/Feature/Fixtures/Auth/DoranLoginTest.php), [LocalPortalSessionTest](../tests/Feature/Fixtures/Auth/LocalPortalSessionTest.php), [OnboardingTest](../tests/Feature/Fixtures/Auth/OnboardingTest.php), [PortalHomeTest](../tests/Feature/Fixtures/Auth/PortalHomeTest.php). Bukti Portal: [DevelopmentPortalLoginTest](../tests/Feature/Portal/Auth/DevelopmentPortalLoginTest.php), [PortalDeviceContentionTest](../tests/Feature/Portal/Auth/PortalDeviceContentionTest.php), [LocalDevelopmentProfileTest](../tests/Feature/Portal/Auth/LocalDevelopmentProfileTest.php), [OnboardingTest](../tests/Feature/Portal/Auth/OnboardingTest.php), [AccountLifecycleTest](../tests/Feature/Portal/Account/AccountLifecycleTest.php), [AccountSettingsTest](../tests/Feature/Portal/Account/AccountSettingsTest.php), [HomeResumeTest](../tests/Feature/Portal/Home/HomeResumeTest.php).

| Fixtures | Kandidat Portal | Paritas dan gap |
| --- | --- | --- |
| `POST /api/auth/doran/login` | `POST /login` | Login Portal menyatukan jalur lokal dan Doran. Tes Portal membuktikan identitas stabil dan penolakan tanpa subject. Pertahankan tes collision identitas, perubahan username, kegagalan provider, dan provisioning bersamaan sebelum pensiun. |
| `POST /api/auth/login` | `POST /login` | Akun lokal dan role teruji. Fixtures memakai limiter 20 per menit, Portal 5. Uji ulang audit penolakan dan throttling sesuai kontrak Portal. |
| `GET /api/auth/me` | `GET /session` | Portal mengembalikan state dan role. Pertahankan cakupan role terkini dan pencabutan sesi. |
| `GET /api/auth/admin` | `GET /dashboard/admin` | Dashboard admin memiliki proyeksi sendiri. Buktikan akses admin dan penolakan role lain. [DashboardTest](../tests/Feature/Portal/Operations/DashboardTest.php) |
| `GET /api/auth/devices` | `GET /account/devices` | Daftar perangkat dan batas slot punya bukti Portal. |
| `DELETE /api/auth/devices/{device}` | `DELETE /account/devices/{device}` | Pertahankan pemeriksaan kepemilikan dan konflik pencabutan perangkat aktif. |
| `POST /api/auth/logout` | `POST /logout` | Cakupan logout dan pemutaran sesi harus mengikuti bootstrap CSRF tiap profil. |
| `POST /api/auth/logout-all` | `POST /account/logout-all` | Portal meminta konfirmasi dan mencabut kredensial. Pertahankan isolasi akun lain. |
| `GET /api/auth/onboarding` | `GET /onboarding` | Portal menguji state terbatas, hasil penolakan, dan polling. |
| `POST /api/auth/onboarding` | `POST /onboarding` | Portal menguji setup non-Creative, replay, dan rotasi sesi. Cocokkan identitas dan katalog departemen. |
| `POST /api/auth/onboarding/logout` | `POST /logout` | Logout disatukan. Verifikasi sesi pending dapat keluar dan tetap tertutup untuk route privat. |
| `POST /api/auth/creative-approvals/{candidate}/decision` | `POST /creative-approvals/{candidate}/decision` | Review scope, slot, dan atomicity tercakup pada Portal. |
| `POST /api/auth/lifecycle/{candidate}/{action}` | `POST /accounts/{account}/resign`, `POST /accounts/{account}/reactivate` | Aksi `resign` dan `reactivate` dipecah. Pertahankan riwayat dan kebutuhan login baru. |
| `GET /api/auth/home` | `GET /home` | Portal memproyeksikan tujuan dan pekerjaan aktif. Cocokkan matriks akses role lama dan tujuan lanjutan. |
| `GET /api/auth/home/modules/{module}` | `GET /home` dan endpoint tujuan domain | Tidak ada route per modul yang sepadan. Fixture mengembalikan peta tautan serta membedakan modul tak dikenal dan modul terlarang. |
| `GET /api/auth/account` | `GET /account` | Profil sendiri teruji. Proyeksi Portal memuat identitas dan kemampuan perubahan sandi. |
| `PATCH /api/auth/account` | `PATCH /account` | Portal membatasi field berdasar role dan memeriksa koreksi format nama. Uji penerimaan dan penolakan field lama sebelum memindahkan bukti. |
| `GET /api/auth/account/photo` | `GET /account/photo` | Foto privat dan pemeriksaan ulang sesi diperlukan. |
| `POST /api/auth/account/photo` | `POST /account/photo` | Tes Portal membuktikan MIME, unggahan, dan byte lama saat gagal. |
| `DELETE /api/auth/account/photo` | `DELETE /account/photo` | Hapus foto sendiri tercakup di Portal. |

## Communication

**Route dan tes** · [Fixtures Communication](../routes/fixtures/communication.php), [Portal Messages](../routes/portal/messages.php), [Notifications](../routes/portal/notifications.php). Bandingkan [ConversationTest](../tests/Feature/Fixtures/Communication/ConversationTest.php), [DirectMessageTest](../tests/Feature/Portal/Messages/DirectMessageTest.php), [NotificationTest](../tests/Feature/Portal/Notifications/NotificationTest.php), dan [SupportTicketTest](../tests/Feature/Portal/Support/SupportTicketTest.php).

| Fixtures | Kandidat Portal | Paritas dan gap |
| --- | --- | --- |
| `GET /api/communication/conversations/{conversation}/messages` | `GET /messages/conversations/{conversation}/messages` | Riwayat memakai akses role dan objek terkini. Pindahkan skenario pencabutan akses dengan thread Support dan Design, serta paginasi yang berlaku. |
| `POST /api/communication/conversations/{conversation}/messages` | `POST /messages/conversations/{conversation}/messages` | Portal menguji idempotency dan akses referensi. Fixture juga menguji kegagalan sinyal, retry, dan lampiran. Pastikan bukti delivery di Portal menutupnya. |
| `GET /api/communication/conversations/{conversation}/messages/{message}/attachment` | `GET /messages/conversations/{conversation}/messages/{message}/attachment` | Uji silang percakapan, cabut akses dan integritas byte pada Portal sebelum pensiun. |
| `GET /api/communication/inbox` | `GET /notifications` dan `POST /notifications/{notification}/open` | Notifikasi Portal memiliki state baca dan pemeriksaan tujuan sendiri. Eskalasi atau pindahkan skenario kegagalan sinyal Fixtures. |

## Support dan Operations

**Route dan tes** · [Fixtures Support](../routes/fixtures/support.php), [Portal Support](../routes/portal/support.php), [Operations](../routes/portal/operations.php). Bandingkan [SupportTest](../tests/Feature/Fixtures/Support/SupportTest.php), [SupportContentionTest](../tests/Feature/Fixtures/Support/SupportContentionTest.php), [Portal SupportTicketTest](../tests/Feature/Portal/Support/SupportTicketTest.php), [DashboardTest](../tests/Feature/Portal/Operations/DashboardTest.php), dan [WorkflowContentionTest MySQL](../tests/Integration/MySql/WorkflowContentionTest.php).

| Fixtures | Kandidat Portal | Paritas dan gap |
| --- | --- | --- |
| `GET /api/support/guides` | `GET /support/guides` | Panduan Portal dan filter punya halaman sendiri. Cocokkan cakupan respons dan akses sesi penuh. |
| `POST /api/support/login-tickets` | `POST /support/login-tickets` | Jalur laporan login tetap submit-only. Portal menguji privasi kontak dan pergantian assignee. |
| `GET /api/support/login-queue` | `GET /support/login-queue` | Visibilitas petugas/assignee teruji pada Portal. Pertahankan matriks akses saat memindahkan tes. |
| `GET /api/support/login-queue/{reference}` | `GET /support/login-queue/{reference}` | Uji referensi dan redaksi data kontak untuk pemanggil yang berbeda. |
| `GET /api/support/operations` | `GET /dashboard/admin`, `GET /support/tickets/summary` | Hitungan dan proyeksi dipisah. Fixture menguji endpoint operasi baca-saja. |
| `GET /api/support/operations/audit` | `GET /operations/activity` | Sumber audit Portal lebih luas. Buktikan redaksi dan izin, termasuk larangan operasi maintenance melalui route audit. |
| `GET /api/support/queue` | `GET /support/tickets/queue` | Portal memiliki filter queue dan assignee. Pertahankan penolakan akses member. |
| `GET /api/support/tickets` | `GET /support/tickets` | Daftar tiket sendiri dan filter perlu bukti dengan pengguna kedua. |
| `POST /api/support/tickets` | `POST /support/tickets` | Portal menguji intake privat, idempotency, lampiran, dan referensi. |
| `GET /api/support/tickets/{ticket}` | `GET /support/tickets/{ticket}` | Pertahankan batas proyeksi riwayat publik, catatan petugas, dan percakapan. |
| `POST /api/support/tickets/{ticket}/claim` | `POST /support/tickets/{ticket}/claim` | Bukti Portal mencakup claim dan satu percakapan. Tes MySQL mencakup lock, rollback, dan replay. SQLite dua koneksi Fixtures memberi bukti tersendiri. |
| `PATCH /api/support/tickets/{ticket}/status` | `PATCH /support/tickets/{ticket}/status` | Portal memiliki checkpoint balasan dan notifikasi. Pertahankan kasus status berulang, aktor lain, dan percakapan baca-saja. |

## ODCS Design

**Route dan tes** · [Fixtures Design](../routes/fixtures/odcs/design.php), [Portal Design](../routes/portal/odcs/design.php). Bandingkan [DesignRequestTest](../tests/Feature/Fixtures/ODCS/Design/DesignRequestTest.php), [DesignExecutionTest](../tests/Feature/Fixtures/ODCS/Design/DesignExecutionTest.php), [DesignWorkflowTest](../tests/Feature/Portal/ODCS/Design/DesignWorkflowTest.php), dan [WorkflowContentionTest MySQL](../tests/Integration/MySql/WorkflowContentionTest.php).

| Fixtures | Kandidat Portal | Paritas dan gap |
| --- | --- | --- |
| `POST /api/odcs/design/requests` | `POST /odcs/design/drafts`, `POST /odcs/design/drafts/{draft}/submit` | Portal memisahkan draft dan submit. Tes mencakup privasi, estimasi, dan alokasi setelah ACC. |
| `GET /api/odcs/design/requests/{design}` | `GET /odcs/design/requests/{design}`, `GET /odcs/design/requests/{design}/timing`, `GET /odcs/design/requests/{design}/outputs` | Fixture menggabungkan data eksekusi. Portal memisahkan proyeksi detail, waktu, dan output. |
| `POST /api/odcs/design/requests/{design}/acc` | `POST /odcs/design/requests/{design}/acc` | Ada bukti revalidasi deadline, replay, satu alokasi dan percakapan, serta locking MySQL. Pertahankan bukti dua koneksi SQLite bila masih menjadi target. |
| `POST /api/odcs/design/requests/{design}/{action}` | Tabel aksi di bawah | Portal membagi aksi menjadi route berizin dan workflow terpisah. |

| Aksi Fixtures | Kandidat Portal | Paritas dan gap |
| --- | --- | --- |
| `start` | `POST /odcs/design/requests/{design}/start` | Timer, antrean, dan larangan timer ganda teruji. |
| `versions` | `POST /odcs/design/requests/{design}/outputs` | Output berversi dan replay, termasuk integritas file, memakai kontrak Portal. |
| `review-internal` | `POST /odcs/design/requests/{design}/review-spv` | Approval versi dan penutupan SLA pengiriman pertama perlu terjaga. |
| `review-orderer` | `POST /odcs/design/requests/{design}/review-orderer`, `POST /odcs/design/requests/{design}/estimate-minor` | Portal memiliki langkah estimasi dan alokasi minor tersendiri. |
| `propose-replacement` | `POST /odcs/design/requests/{design}/replacements` | Proposal harus mempertahankan provenance pekerjaan asal. |
| `decide-replacement` | `POST /odcs/design/requests/{design}/replacements/{proposal}/decision` | Uji atomicity, histori asal, dan satu rating. |
| `handoff-mode` | `POST /odcs/design/requests/{design}/handoff` | Pemilihan mode dipisah dari konfirmasi dan rating. |
| `handoff` | `POST /odcs/design/requests/{design}/handoff/confirm` | Pertahankan aturan serah terima sebelum rating dan penolakan aksi di luar state. |
| `rating` | `POST /odcs/design/requests/{design}/rating` | Cakupan perlu menjaga satu rating termasuk pengganti. |
| `reassign` | `POST /odcs/design/requests/{design}/reassign` | Portal menguji snapshot kapasitas, timer lama, dan pencabutan peserta sebelumnya. |

## ODCS Video

**Route dan tes** · [Fixtures Video](../routes/fixtures/odcs/video.php), [Portal Production](../routes/portal/odcs/production.php), [Portal Video](../routes/portal/odcs/video.php). Bandingkan [VideoTest](../tests/Feature/Fixtures/ODCS/Video/VideoTest.php), [VideoPreproductionTest](../tests/Feature/Portal/ODCS/Video/VideoPreproductionTest.php), dan [ProductionIntakeTest](../tests/Feature/Portal/ODCS/Production/ProductionIntakeTest.php). Fixture membatasi SQLite in-memory dengan daftar manager dan kru yang disetel di tes. Portal menguji penugasan role dan objek pada request produksi.

| Fixtures | Kandidat Portal | Paritas dan gap |
| --- | --- | --- |
| `POST /api/odcs/video/requests` | `POST /odcs/production/requests`, `POST /odcs/production/requests/{production}/submit` | Portal memisahkan intake dan submit dengan jenis video. |
| `GET /api/odcs/video/requests/{video}` | `GET /odcs/production/requests/{production}`, `GET /odcs/production/requests/{production}/preproduction`, `GET /odcs/production/requests/{production}/outputs` | Detail request, preproduction, dan histori output terbagi. |
| `POST /api/odcs/video/requests/{video}/{action}` | Tabel aksi di bawah | Gap otorisasi kuota, transisi shooting, dan monitoring menahan pensiun. |

| Aksi Fixtures | Kandidat Portal | Paritas dan gap |
| --- | --- | --- |
| `brief` | `PUT /odcs/production/requests/{production}/brief` | Revisi brief berversi. |
| `brief-acc` | `POST /odcs/production/requests/{production}/brief-acc` | Dua persetujuan untuk versi berlaku diuji di kedua profil. |
| `assign` | `PUT /odcs/production/requests/{production}/assignments/{stage}` | Portal mengotorisasi tiap tahap dan menjaga versi aktif. |
| `plan` | `PUT /odcs/production/requests/{production}/preproduction`, `POST /odcs/production/agendas` | Fixture merencanakan tanggal tahap pada task. Portal memisahkan materi pra-produksi dari agenda. |
| `authorize` | — | Fixture memesan kuota dan memulai shooting. Tes kuota bulanan dan reservasi sekali belum punya pengganti langsung. |
| `shoot` | — | Fixture merekam referensi shooting dan transisi ke editing. Penugasan shooting dan agenda Portal memberi konteks, dengan kontrak aksi berbeda. |
| `output` | `POST /odcs/production/requests/{production}/outputs` | Submit output versi baru teruji. |
| `review` | `POST /odcs/production/requests/{production}/outputs/{output}/review` | Pertahankan akses manager dan penolakan output lama. |
| `revise` | `POST /odcs/production/requests/{production}/outputs/{output}/revise` | Portal punya aksi revisi per output. Cocokkan efek keputusan dengan state review Fixture sebelum memindahkan bukti. |
| `handoff` | `POST /odcs/production/requests/{production}/outputs/{output}/accept` | Portal mengikat penerimaan pada output yang sudah direview. Cocokkan hasil orderer dan batas replay. |
| `publish` | `POST /odcs/production/requests/{production}/outputs/{output}/publication` | Bukti publikasi disimpan setelah acceptance. Payload dan status berbeda. |
| `monitor` | — | Fixture memisahkan transisi monitoring setelah unggah. Catatan publikasi Portal tidak membuktikan aksi monitoring terpisah. |

## ODCS Photo dan Agenda Produksi

**Route dan tes** · [Fixtures Photo](../routes/fixtures/odcs/photo.php), [Fixtures Agenda](../routes/fixtures/odcs/production.php), [Portal Photo](../routes/portal/odcs/photo.php), [Portal Production](../routes/portal/odcs/production.php). Bandingkan [PhotoTest](../tests/Feature/Fixtures/ODCS/Photo/PhotoTest.php) dan [ProductionIntakeTest](../tests/Feature/Portal/ODCS/Production/ProductionIntakeTest.php). Fixture mengikat manager dan PIC lewat konfigurasi SQLite in-memory. Portal memeriksa akses request produksi, role, penugasan tahap dan versi output.

| Fixtures | Kandidat Portal | Paritas dan gap |
| --- | --- | --- |
| `POST /api/odcs/photo/requests` | `POST /odcs/production/requests`, `POST /odcs/production/requests/{production}/submit` | Intake photo dan submit dipisah. |
| `GET /api/odcs/photo/requests/{photo}` | `GET /odcs/production/requests/{production}`, `GET /odcs/production/requests/{production}/moodboards` | Detail request dan versi moodboard ada pada proyeksi masing-masing. |
| `POST /api/odcs/photo/requests/{photo}/{action}` | Tabel aksi di bawah | Perlu kecocokan state handoff sebelum memindahkan bukti. |
| `POST /api/odcs/production/agendas` | `POST /odcs/production/agendas` | Keduanya menjadwalkan foto dan video bersama. Cocokkan konflik jadwal, persyaratan task, dan kepemilikan PIC. |
| `GET /api/odcs/production/agendas/{agenda}` | `GET /odcs/production/agendas/{agenda}` | Proyeksi detail Portal memakai relasi agenda/task terpadu. Pertahankan kontrol akses manager/PIC. |
| `POST /api/odcs/production/agendas/{agenda}/finish` | — | Fixture menyimpan waktu selesai dan catatan tanpa menyelesaikan task peserta. Aksi update atau cancel di Portal punya efek berbeda. |

| Aksi Fixtures | Kandidat Portal | Paritas dan gap |
| --- | --- | --- |
| `assign` | `PUT /odcs/production/requests/{production}/moodboards/assignment` | Penugasan Portal spesifik pada moodboard. |
| `moodboard` | `POST /odcs/production/requests/{production}/moodboards` | Histori versi dan penolakan penulis yang tidak ditugaskan teruji. |
| `review` | `POST /odcs/production/requests/{production}/moodboards/{version}/decision` | Keputusan pada versi aktif diuji. |
| `offer` | `POST /odcs/production/requests/{production}/outputs`, `POST /odcs/production/requests/{production}/outputs/{output}/review` | Portal mengirim output dan meminta review. Fixture menyimpan referensi hasil pada task. |
| `receive` | `POST /odcs/production/requests/{production}/outputs/{output}/accept` | Pertahankan bukti bahwa hanya orderer menerima hasil yang sah. |

## Creative Space

**Route dan tes** · [Fixtures Creative Space](../routes/fixtures/creative-space.php), [Portal Creative Space](../routes/portal/creative-space.php). Bandingkan [CreativeSpaceTest Fixtures](../tests/Feature/Fixtures/CreativeSpace/CreativeSpaceTest.php), [AssessmentTest](../tests/Feature/Fixtures/CreativeSpace/AssessmentTest.php), [CreativeSpaceTest Portal](../tests/Feature/Portal/CreativeSpace/CreativeSpaceTest.php), dan [ProductionIntakeTest](../tests/Feature/Portal/ODCS/Production/ProductionIntakeTest.php). Pembentukan rubrik, sumber profil, grant penilai, dan bukti snapshot perlu ditinjau sebelum pensiun.

| Fixtures | Kandidat Portal | Paritas dan gap |
| --- | --- | --- |
| `GET /api/creative-space/directory` | `GET /creative-space/directory` | Portal membaca keanggotaan live. Pertahankan pembatasan direktori dan akun yang keluar. |
| `GET /api/creative-space/membership-history/{member}` | `GET /creative-space/membership-history/{member}` | Cakupan mencakup interval terpisah dan histori yang diizinkan. |
| `GET /api/creative-space/showcase/{member}` | `GET /creative-space/showcase/{member}` | Sumber profil kerja Portal berbeda dari profil sintetis Fixtures. |
| `GET /api/creative-space/showcase/{member}/photo` | `GET /creative-space/showcase/{member}/photo` | Pertahankan revalidasi akses viewer dan subjek. Sumber foto berpindah ke tabel profil Portal. |
| `PUT /api/creative-space/assessments/{member}/{period}` | `PUT /creative-space/assessments/{member}/{period}` | Portal mensyaratkan rubrik eksplisit dan mengecek akses role per bagian. |
| `POST /api/creative-space/assessments/{member}/{period}/correct` | `POST /creative-space/assessments/{member}/{period}/correct` | Koreksi dan audit perlu mempertahankan versi sebelumnya. |
| `POST /api/creative-space/assessments/{member}/{period}/publish` | `POST /creative-space/assessments/{member}/{period}/publish` | Snapshot Portal immutable dengan bukti produksi. Buktikan penolakan penilai/penerbit yang tidak berwenang. |
| `GET /api/creative-space/reports/{member}/{period}` | `GET /creative-space/reports/{member}/{period}/summary` | Route ringkasan eksplisit pada Portal. |
| `GET /api/creative-space/reports/{member}/{period}/detail` | `GET /creative-space/reports/{member}/{period}` | Route detail menjadi root laporan periode. |
| `GET /api/creative-space/reports/{member}/{period}/pdf` | `GET /creative-space/reports/{member}/{period}/pdf` | Pertahankan kontrol akses laporan dan PDF pada snapshot yang sama. |

## Retail

**Route dan tes** · [Fixtures Retail](../routes/fixtures/retail.php), [Portal Retail](../routes/portal/retail.php). Bandingkan [RetailTest](../tests/Feature/Fixtures/Retail/RetailTest.php) dan [RetailWorkflowTest](../tests/Feature/Portal/Retail/RetailWorkflowTest.php). Fixtures menggunakan actor dari konfigurasi domain serta grant berbasis scope. Portal memakai role dan izin akun yang berlaku.

| Fixtures | Kandidat Portal | Paritas dan gap |
| --- | --- | --- |
| `PUT /api/retail/access/{scope}/{user}` | `PUT /retail/branding-access/{account}`, `PUT /retail/performance-access/{account}` | Aksi `branding` dan `report` dipisah. Pertahankan akses minimum untuk masing-masing scope. |
| `PATCH /api/retail/openings/{opening}` | `PATCH /retail/openings/{opening}` | Portal menguji revisi jadwal dan histori tahap tanpa mengubah deadline KV. |
| `GET /api/retail/performance` | `GET /retail/performance` | Portal memakai agregasi baru dan mengecualikan pekerjaan batal dari metrik yang relevan. Cocokkan rentang, izin, dan definisi hitungan. |
| `POST /api/retail/stores` | `POST /retail/stores` | Identitas cabang resmi, replay, dan kandidat duplikat teruji. |
| `GET /api/retail/stores/{store}` | `GET /retail/stores/{store}` | Proyeksi branding perlu membuktikan pencegahan kebocoran histori KV. |
| `PATCH /api/retail/stores/{store}` | `PATCH /retail/stores/{store}` | Koreksi dan histori perubahan tercakup pada Portal. |
| `POST /api/retail/stores/{store}/openings` | `POST /retail/stores/{store}/openings` | Portal memetakan event pembukaan dan tahap berversi. |
| `POST /api/retail/tasks` | `POST /retail/tasks` | Vendor, cabang, assignee, CC, serta replay perlu dipertahankan. |
| `GET /api/retail/tasks` | `GET /retail/tasks` | Periksa hasil berdasarkan role dan peserta, serta perbedaan urutan/paginasi. |
| `GET /api/retail/tasks/{task}` | `GET /retail/tasks/{task}` | Pertahankan cakupan detail dan akses terkini setelah reassignment. |
| `PATCH /api/retail/tasks/{task}/deadline` | `PATCH /retail/tasks/{task}/deadline` | Perubahan deadline dan histori teruji. |
| `POST /api/retail/tasks/{task}/files` | `POST /retail/tasks/{task}/files` | Jenis file, versi, integritas, dan replay tergantung role dan state task. |
| `GET /api/retail/tasks/{task}/files/{file}` | `GET /retail/tasks/{task}/files/{file}` | Pertahankan penolakan file setelah pencabutan akses. |
| `PATCH /api/retail/tasks/{task}/people` | `PATCH /retail/tasks/{task}/people` | Portal menguji perubahan assignee/CC dan dampak pada file serta notifikasi. |
| `POST /api/retail/tasks/{task}/status` | `POST /retail/tasks/{task}/status` | Pertahankan approval eksternal, bukti file, dan waktu pengiriman aktual. |
| `GET /api/retail/timeline` | `GET /retail/timeline` | Cocokkan hitungan pembukaan unik dan akses branding. |

## Forms

**Route dan tes** · [Fixtures Forms](../routes/fixtures/forms.php), [Portal Forms](../routes/portal/forms.php). Bandingkan [FormTest](../tests/Feature/Fixtures/Forms/FormTest.php) dan [FormWorkflowTest](../tests/Feature/Portal/Forms/FormWorkflowTest.php). Fixture punya izin editor/penerbit pembaca per form. Portal membedakan pemilik draft, grant respons/ekspor, dan jalur publik terbatas. Status versi dan identitas pengisi harus dilacak terpisah.

| Fixtures | Kandidat Portal | Paritas dan gap |
| --- | --- | --- |
| `POST /api/forms` | `POST /forms/drafts` | Draft Portal privat, berversi, dan mendukung idempotency. |
| `PATCH /api/forms/{form}/draft` | `PUT /forms/drafts/{form}` | Penyimpanan kontrak berbeda metode. Pertahankan versi dan cek akses editor. |
| `GET /api/forms/{form}/preview` | `GET /forms/drafts/{form}` | Portal membuka draft pemilik. Definisi preview Fixtures memakai route dan izin tersendiri. |
| `POST /api/forms/{form}/preview` | `POST /forms/drafts/{form}/preview` | Preview berisolasi dari versi terbit dan respons. |
| `POST /api/forms/{form}/publish` | `POST /forms/drafts/{form}/publish` | Versi immutable dan publikasi ditolak untuk definisi tanpa dukungan. |
| `POST /api/forms/{form}/close` | `POST /forms/drafts/{form}/close` | Penutupan memblokir pengisian sesuai jalur yang digunakan. |
| `GET /api/forms/{form}/fill` | `GET /forms/{form}/public` sebagai kandidat terbatas | Fixture menuntut aktor aktif. Portal public hanya melayani jenis publik dan versi terbuka. Belum ada pengganti GET pengisian autentikasi yang setara. |
| `POST /api/forms/{form}/responses` | `POST /forms/{form}/responses` | Uji keunikan respons lintas versi dan replay setelah versi berganti. |
| `GET /api/forms/{form}/responses` | `GET /forms/{form}/responses` | Akses baca respons berbeda dari izin ekspor. |
| `PATCH /api/forms/{form}/responses/{response}` | `PUT /forms/{form}/responses/{response}` | Portal mengedit berdasarkan definisi asli. Pertahankan batas kepemilikan dan konfigurasi edit versi lama. |
| `GET /api/forms/{form}/export` | `GET /forms/{form}/responses/export` | Pertahankan grant ekspor terpisah, privasi, dan cakupan versi. |
| `GET /api/forms/{form}/versions/{version}` | — | Portal menyimpan definisi versi dan menggunakannya untuk edit. Belum ada endpoint baca definisi historis yang setara untuk pemegang grant respons. |

## Peta data dan dependensi

Peta mencakup semua 42 tabel berawalan `fixture_` pada hasil migrasi bersih. Kolom Portal menunjukkan padanan tanggung jawab data. Gunakan [peta domain](domains.md) untuk menelusuri migrasi dan aksi pemilik.

| Domain | Tabel Fixtures | Tabel Portal atau penyimpanan bersama | Ketergantungan dan gap |
| --- | --- | --- | --- |
| Auth dan Account | `fixture_profile_photos` | `portal_profile_photos`. Identitas dan sesi memakai `users`, `auth_identities`, `user_roles`, `account_device_sessions`, `auth_audit_events`, `onboarding_states`, `creative_approval_requests`, dan `creative_memberships` pada kedua profil. | Showcase membaca foto Fixture. Migrasi historis berlabel fixture juga membuat tabel bersama. [Migrasi onboarding](../database/migrations/2026_12_05_090300_create_fixture_onboarding_schema.php) |
| Communication | `fixture_conversations`, `fixture_conversation_members`, `fixture_messages`, `fixture_message_notifications` | `conversations`, `conversation_members`, `messages`, `message_files`, `message_references`, `notifications`, `notification_recipients`, `notification_broadcast_deliveries` | ACC Design dan claim Support Fixtures membuat percakapan pada skema ini. Pindahkan bukti delivery dan kegagalan sinyal. [Migrasi komunikasi](../database/migrations/2026_12_05_090500_create_fixture_communication_schema.php) |
| Support | `fixture_support_tickets`, `fixture_support_events`, `fixture_support_login_tickets` | `support_tickets`, `support_events`, `support_ticket_files`, `support_login_tickets`, `support_login_ticket_events` | Audit Operations membaca data Support Fixtures. Claim menulis percakapan Fixture. [ClaimFixtureSupportTicket](../app/Services/Fixtures/Support/ClaimFixtureSupportTicket.php) |
| ODCS Design | `fixture_design_requests`, `fixture_design_allocations`, `fixture_design_versions`, `fixture_design_reviews`, `fixture_design_events` | `design_request_drafts`, `design_requests`, `design_request_allocations`, `design_outputs`, `design_output_reviews`, `design_orderer_reviews`, `design_request_events`, `design_work_sessions`, `design_replacement_proposals`, `design_handoffs`, `design_reassignments` | Assessment Fixtures membaca bukti Design. Percakapan dibuat saat ACC. Review dan histori Portal tersebar menurut jenis aksi. [AssessmentController](../app/Http/Controllers/Fixtures/CreativeSpace/AssessmentController.php) · [DesignController](../app/Http/Controllers/Fixtures/ODCS/Design/DesignController.php) |
| ODCS Video | `fixture_video_tasks`, `fixture_video_briefs`, `fixture_video_outputs`, `fixture_video_brief_approvals`, `fixture_video_quota`, `fixture_video_events` | `production_requests`, `production_request_briefs`, `production_outputs`, `production_brief_approvals`, `production_publication_records`, `video_preproduction_versions`, `video_assignment_events`, `video_priority_events` | Kuota dan rangkaian event Video Fixture belum punya padanan langsung. Agenda Fixture mengacu pada task video. [Migrasi Video Fixture](../database/migrations/2026_12_05_091000_create_fixture_video_schema.php) |
| ODCS Photo dan Agenda | `fixture_photo_tasks`, `fixture_photo_moodboards`, `fixture_production_agendas`, `fixture_production_agenda_photos`, `fixture_production_agenda_videos` | `production_requests`, `production_photo_moodboards`, `production_agendas`, `production_agenda_tasks`, `production_agenda_events`, `production_outputs` | Portal menyatukan relasi foto/video pada agenda. Waktu selesai dan catatan Fixture perlu keputusan. [Migrasi agenda Fixture](../database/migrations/2026_12_05_091200_create_fixture_production_agendas.php) |
| Creative Space | `fixture_creative_profiles`, `fixture_assessment_grants`, `fixture_assessments`, `fixture_assessment_reports` | `creative_work_profiles`, `user_permissions`, `creative_assessments`, `creative_assessment_events`, `creative_assessment_reports`, serta `creative_memberships` bersama | Bandingkan izin penilai berdasarkan bagian penilaian dan subjek. Foto dan keanggotaan dipakai lintas domain. [Migrasi Assessment Fixture](../database/migrations/2026_12_05_091400_create_fixture_assessments.php) |
| Retail | `fixture_retail_access`, `fixture_retail_assignees`, `fixture_retail_branding_events`, `fixture_retail_cc`, `fixture_retail_events`, `fixture_retail_files`, `fixture_retail_openings`, `fixture_retail_stages`, `fixture_retail_stores`, `fixture_retail_tasks`, `fixture_retail_vendors` | `user_permissions`, `retail_kv_people`, `retail_kv_events`, `retail_kv_files`, `retail_kv_tasks`, `retail_store_events`, `retail_opening_events`, `retail_store_openings`, `retail_opening_stages`, `retail_stores`, `retail_vendors` | Portal menyimpan assignee dan CC pada satu tabel ber-role, dengan struktur event, izin, dan identitas cabang tersendiri. [Migrasi Retail Fixture](../database/migrations/2026_12_05_091600_create_fixture_retail_schema.php) |
| Forms | `fixture_forms`, `fixture_form_versions`, `fixture_form_responses` | `portal_form_drafts`, `portal_form_versions`, `portal_form_responses`, `portal_form_response_access`, `portal_form_response_exports`, `portal_form_retention_events` | Portal memisahkan izin, ekspor, dan retensi. Definisi versi asli tetap diperlukan untuk pengeditan historis. [Migrasi Forms Fixture](../database/migrations/2026_12_05_091500_create_fixture_form_schema.php) |

Tes Portal juga mengecek bahwa tabel Fixtures tetap kosong, termasuk [Support](../tests/Feature/Portal/Support/SupportTicketTest.php), [Retail](../tests/Feature/Portal/Retail/RetailWorkflowTest.php), [Design](../tests/Feature/Portal/ODCS/Design/DesignWorkflowTest.php), [Production](../tests/Feature/Portal/ODCS/Production/ProductionIntakeTest.php), [Messages](../tests/Feature/Portal/Messages/DirectMessageTest.php), [Forms](../tests/Feature/Portal/Forms/FormWorkflowTest.php), dan [Creative Space](../tests/Feature/Portal/CreativeSpace/CreativeSpaceTest.php). Sebelum mengusulkan penghapusan tabel, catat bukti pemisahan yang dilindungi setiap asersi dan buktikan padanannya. Riwayat migrasi dan tabel bersama memiliki penilaian kompatibilitas tersendiri.

## Usulan urutan pensiun

1. **Pindahkan skenario Account sendiri dan Retail terlebih dahulu.** Profil/foto sendiri, KV, dan pembukaan Retail punya bukti Portal untuk siklus utama. Tutup gap pencabutan izin, proyeksi branding, dan laporan sebelum mengusulkan pensiun route. Simpan foto Fixture selagi dirujuk Showcase.
2. **Kerjakan Support dan Communication sebagai satu kelompok dependensi.** Buktikan claim, status, audit, lampiran, retry sinyal, serta notifikasi pada Portal. Pertahankan bukti contention SQLite sampai engine target diputuskan. Tahan tabel percakapan selagi masih dipakai ACC Design dan konsumen Fixtures lain.
3. **Pindahkan Creative Space sebelum membersihkan data Design.** Validasi rubrik, cakupan bagian penilaian, foto, PDF, dan publikasi snapshot. Lanjutkan Design dengan bukti timer, pengganti, rating, reassignment, dan ACC bersamaan, serta pastikan pemakai bukti lintas domain sudah berpindah.
4. **Tahan Auth/Doran yang dipakai untuk setup lintas suite.** Pensiun setelah Portal membuktikan provisioning bersamaan, collision subject dan username, kegagalan provider, sesi pending, dan izin Home. Jaga tes fail-closed pada profil pengganti sebelum mengubah fixture bootstrap.
5. **Tahan Video, Photo/Agenda, dan Forms untuk keputusan pemilik proses.** Putuskan kuota, transisi shooting, monitoring, efek finish agenda, pengisian autentikasi, dan akses definisi versi historis. Setiap gap memerlukan padanan teruji atau persetujuan eksplisit untuk menghentikan perilakunya.

Urutan di atas memprioritaskan pemindahan bukti. Pensiun route dan penyimpanan memerlukan usulan terpisah bagi Project Owner. Fase analisis ini menghasilkan inventaris dan prasyarat.

## Verifikasi inventaris

- Cocokkan metode dan URI registrasi `php artisan route:list --json -v` yang memiliki middleware `RequireLocalPortalFixture` dengan kolom Fixtures. Periksa kandidat Portal terhadap registrasi yang sama dan pilihan parameter terhadap `whereIn` di file route.
- Cocokkan hasil `rg --files routes/fixtures tests/Feature/Fixtures -g '*.php'` dengan file route dan tes yang ditautkan. Periksa juga path tes Portal dan migrasi.
- Pada SQLite `:memory:` dengan profil Testing, jalankan migrasi dalam proses PHP yang sama dengan query `SELECT name FROM sqlite_master WHERE type = 'table' AND substr(name, 1, 8) = 'fixture_' ORDER BY name`. Bandingkan nama unik dengan matriks data.
