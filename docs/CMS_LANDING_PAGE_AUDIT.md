# Audit CMS Landing Page

Tanggal pemeriksaan: 2026-11-29  
Ruang lingkup: frontend CMS dan landing publik, API, middleware permission, controller/service, model, migration, cache, storage, automated tests, lint, dan production build.

## Ringkasan Eksekutif

**Status keseluruhan: FAIL untuk kesiapan rilis.** Jalur CMS terhubung dan 85 route CMS terdaftar, tetapi ditemukan bug fungsional yang memblokir beberapa modul, endpoint galeri publik yang tidak tersedia di API client, serta risiko keamanan pada script kustom dan upload media. Interaksi CRUD langsung melalui browser belum diuji, sehingga keberhasilan seluruh operasi create/update/delete tidak dapat diklaim.

Temuan prioritas tertinggi:

1. **High — stored JavaScript publik**: pengaturan umum menerima script mentah yang kemudian dieksekusi untuk semua visitor. Pemegang `landing-cms.manage` dapat memengaruhi kode yang berjalan pada browser pengunjung.
2. **High — pustaka media dan pemilih kategori gagal membaca response paginated**, sehingga pustaka media tampak kosong dan kategori tidak tersedia di beberapa formulir.
3. **High — detail album galeri tidak dapat diminta dari API client frontend.**
4. **High — formulir kontak mengonfirmasi sukses tanpa mengirim data** ke backend.
5. **Medium — endpoint detail event publik tidak membatasi status publikasi**, berlawanan dengan agregat landing page.

## Cakupan dan Status Modul

Status didasarkan pada source inspection, route listing, dan/atau command yang dicatat pada bagian Hasil Pengujian. `WARNING` berarti kode/kontrak diperiksa, tetapi workflow end-to-end belum dibuktikan. `NOT TESTED` berarti tidak ada pengujian runtime yang memadai.

| Modul/fitur | Jalur yang diperiksa | Status | Catatan |
|---|---|---|---|
| Hero slides | `CmsHeroSlidesPage`, `CmsCollectionPage`, `HeroSlideController`, `HeroSlide`, `hero_slides` | WARNING | Route dan CRUD generik tersedia; field `video_url` diterima admin tetapi tidak dirender publik. CRUD browser dan reorder belum diuji. |
| Services | `CmsServicesPage`, `LandingServiceController`, `LandingService`, landing sections | WARNING | CRUD/kategori tersedia di kode; pemilih kategori terdampak response nesting. Fallback statis dapat muncul saat data CMS kosong. |
| Features/advantages | `CmsFeaturesPage`, `LandingFeatureController`, `LandingFeature`, `AdvantagesSection` | WARNING | CRUD terdaftar; fallback statis membuat nonaktif/hapus semua tidak menghasilkan section kosong. |
| Statistics | `CmsStatisticsPage`, `LandingStatisticController`, `LandingStatistic`, `LandingController::resolveStatisticValue` | WARNING | Source dinamis menghitung resident/unit/cluster; query dan pemetaan belum diuji terhadap data runtime. |
| Events | `CmsEventsPage`, `LandingEventController`, `LandingEvent`, endpoint detail publik | FAIL | Endpoint detail hanya memfilter `active()`, bukan `published()`. |
| Articles/news | `CmsArticlesPage`, `LandingArticleController`, `LandingArticle`, `NewsSection` | WARNING | CRUD dan slug-detail ada; pemilih kategori terdampak response nesting. Draft/schedule belum diuji end-to-end. |
| Testimonials | `CmsTestimonialsPage`, `LandingTestimonialController`, `LandingTestimonial`, `TestimonialsSection` | WARNING | CRUD terdaftar; fallback statis dapat mengaburkan keadaan semua entri nonaktif. |
| Partners | `CmsPartnersPage`, `LandingPartnerController`, `LandingPartner`, `PartnersSection` | WARNING | CRUD terdaftar; fallback statis dapat mengaburkan keadaan semua entri nonaktif. |
| FAQ | `CmsFaqsPage`, `LandingFaqController`, `LandingFaq`, `FaqSection` | WARNING | Pemilih kategori terdampak response nesting; CRUD dan render publik belum dijalankan. |
| Categories | `CmsCategoriesPage`, `LandingContentCategoryController`, `LandingContentCategory` | FAIL | Pemakai kategori membaca response pada tingkat nesting keliru; dropdown Articles, FAQs, Services, dan Gallery Albums kosong. |
| Navigation menu | `CmsNavMenuItemsPage`, `NavMenuItemController`, `NavMenuItem`, header/footer | WARNING | API mengelola item aktif dan urutan; alur tampilan/perubahan belum diuji browser. |
| Social links | `CmsSocialLinksPage`, `LandingSocialLinkController`, `LandingSocialLink`, footer | WARNING | Route dan CRUD tersedia; validitas URL, target link, dan tampilan responsif perlu uji runtime. |
| Gallery albums | `CmsGalleryAlbumsPage`, `LandingGalleryAlbumController`, model/migration, `GallerySection` | FAIL | Pemilih kategori terdampak response nesting; modal publik tidak dapat memuat detail karena `api.landing.galleryAlbum` tidak ada. |
| Gallery items | `LandingGalleryItemController`, nested gallery-item API, UI album | WARNING | Backend/API menyediakan update, tetapi UI hanya tambah/urut/hapus; edit caption/video tidak tersedia. |
| Pustaka media/upload | `CmsMediaLibraryPage`, `CmsImageField`, `MediaController`, `MediaProcessingService`, `MediaAsset` | FAIL | Pembacaan response list/pagination salah; ekstensi file publik mengikuti nama asli unggahan. Upload langsung tidak diuji. |
| Header settings | `CmsHeaderSettingsPage`, `LandingHeaderSettingController`, model | WARNING | Show/update dan permission route terdaftar; simpan dan render belum diuji melalui browser/API dengan token. |
| About settings | `CmsAboutSettingsPage`, controller/model/migration | WARNING | Show/update terdaftar; upload relasi dan tampilan belum diuji. |
| Contact settings | `CmsContactSettingsPage`, controller/model | WARNING | Pengaturan detail kontak tersedia; form pesan publik bukan integrasi backend dan hanya simulasi. |
| Footer settings | `CmsFooterSettingsPage`, controller/model | WARNING | Quick links memakai item navigasi aktif; konsistensi konfigurasi belum diuji runtime. |
| SEO settings | `CmsSeoSettingsPage`, controller/model, `LandingPage` | WARNING | Metadata dasar dipasang; `og_image_media_id` tidak menghasilkan `og:image`/`twitter:image`. SSR/social crawler juga tidak didukung menurut implementasi CSR. |
| General/site settings | `CmsGeneralSettingsPage`, `SiteSettingController`, `SiteSetting`, landing head effects | FAIL | Script mentah dieksekusi visitor; validasi color/URL/script tidak ketat. Simpan dan maintenance mode belum diuji runtime. |
| Public landing aggregate | `LandingController::content`, `LandingContentCache`, `LandingContentContext`, seluruh section | WARNING | Cache aggregate, eager loading, endpoint publik diperiksa; cache invalidation dan state error/loading belum diuji menyeluruh. |
| Public article detail | `LandingController::article`, API client, detail page | WARNING | Query membatasi artikel aktif dan published; navigasi slug belum diuji di browser. |
| Public event detail | `LandingController::event`, API client, detail page | FAIL | Draft aktif dapat diambil lewat slug; agregat utama memakai filter published. |
| Public gallery detail | `LandingController::galleryAlbum`, API client, `GallerySection` | FAIL | Backend route ada, frontend method tidak ada. |
| Identity/favicon | `LandingController::identity`, site identity test | PASS | Dua automated test untuk fallback dan prioritas favicon lulus. |
| Authentication/authorization CMS | `AppRoutes.jsx`, `routes/api.php`, role/permission setup | WARNING | Halaman dan grup API CMS memakai `landing-cms.manage`; route listing mengonfirmasi terdaftar. Matriks user tanpa permission belum diuji oleh test CMS khusus. |
| Responsive UI/accessibility | CMS drawers, forms, tables, landing CSS/sections | NOT TESTED | Pemeriksaan source saja; tidak ada browser viewport, keyboard, screen reader, atau interaksi perangkat. Drawer fixed-width dan icon-only action perlu verifikasi mobile/accessibility. |

## Temuan dan Rekomendasi

| ID / prioritas | Status | Temuan, lokasi, dampak | Rekomendasi |
|---|---|---|---|
| SEC-01 / **High** | FAIL | `SiteSettingController` menerima `analytics_script`, `pixel_script`, dan `custom_js` sebagai string bebas; `LandingPage` menambahkannya sebagai elemen `<script>` publik. Hak `landing-cms.manage` diberikan pada role CMS operasional. Script berbahaya dapat berjalan dalam origin situs dan mengakses sesi/data visitor yang tersedia di origin. [SiteSettingController.php](../app/Http/Controllers/Api/V1/Cms/SiteSettingController.php) [LandingPage.jsx](../frontend/src/pages/LandingPage.jsx) [RolePermissionSeeder.php](../database/seeders/RolePermissionSeeder.php) | Hapus eksekusi JS bebas atau batasi ke Super Admin tepercaya dengan persetujuan/audit. Untuk analytics, gunakan field ID/config tervalidasi atau allowlist vendor; terapkan CSP dan batas panjang input. |
| SEC-02 / **High** | WARNING | `MediaProcessingService` menyimpan unggahan memakai ekstensi client `getClientOriginalExtension()` pada disk `public`. Validasi `image` dan pemrosesan Intervention mengurangi risiko konten bukan gambar, tetapi ekstensi masih dipilih client; risiko eksekusi bergantung pada konfigurasi server/storage deployment. [MediaController.php](../app/Http/Controllers/Api/V1/MediaController.php) [MediaProcessingService.php](../app/Services/MediaProcessingService.php) [filesystems.php](../config/filesystems.php) | Tentukan ekstensi/MIME dari hasil decode server, simpan hanya format image yang diizinkan, gunakan nama acak dan nonaktifkan eksekusi script pada storage publik. Uji deployment aktual di staging. |
| CMS-01 / **High** | FAIL | `CmsMediaLibraryPage` mengambil `data?.data?.data` dan `data?.data?.meta`, sementara `ApiResponse::paginated()` mengirim `data` sebagai array langsung dan `meta` sebagai sibling. Interceptor Axios mengembalikan body response, jadi level nesting UI tidak ada. Daftar media kosong dan pagination tidak muncul. [CmsMediaLibraryPage.jsx](../frontend/src/pages/cms/CmsMediaLibraryPage.jsx) [ApiResponse.php](../app/Http/Responses/ApiResponse.php) [http.js](../frontend/src/api/http.js) | Samakan kontrak: item dari `response.data`, metadata dari `response.meta`; tambahkan test komponen/contract API. |
| CMS-02 / **High** | FAIL | Pemilih kategori pada Articles, FAQs, Services, dan Gallery Albums memakai `(categories.data?.data?.data || [])`, dengan kesalahan nesting serupa. Dropdown kategori kosong walaupun API mengirim kategori. [CmsArticlesPage.jsx](../frontend/src/pages/cms/CmsArticlesPage.jsx) [CmsFaqsPage.jsx](../frontend/src/pages/cms/CmsFaqsPage.jsx) [CmsServicesPage.jsx](../frontend/src/pages/cms/CmsServicesPage.jsx) [CmsGalleryAlbumsPage.jsx](../frontend/src/pages/cms/CmsGalleryAlbumsPage.jsx) | Perbaiki kontrak pembacaan dan uji opsi kategori untuk setiap group (`news`, `faq`, `service`, `gallery`). |
| CMS-03 / **High** | FAIL | `GallerySection` memanggil `api.landing.galleryAlbum(slug)`, tetapi objek `landing` hanya menyediakan `content`, `article`, `event`, dan `identity`. Klik album menyebabkan query gagal; UI tidak menampilkan error sehingga album tampak kosong. Endpoint backend tersedia. [GallerySection.jsx](../frontend/src/components/landing/sections/GallerySection.jsx) [estateApi.js](../frontend/src/services/estateApi.js) [api.php](../routes/api.php) | Tambahkan method API dengan encoding slug dan tampilkan error/retry; test modal gallery dengan response sukses dan gagal. |
| PUB-01 / **High** | FAIL | `ContactSection` memanggil `submitContactMessage()` lokal yang hanya menunggu 800 ms lalu resolve; tidak ada API request atau endpoint contact message. Form menampilkan toast berhasil dan mereset isian tanpa mengirim pesan. [ContactSection.jsx](../frontend/src/components/landing/sections/ContactSection.jsx) [estateApi.js](../frontend/src/services/estateApi.js) | Implementasikan endpoint publik dengan rate limit, validasi, anti-spam, penyimpanan/notifikasi dan error handling. Sampai tersedia, jangan menyatakan pesan terkirim. |
| PUB-02 / **Medium** | FAIL | Agregat `LandingController::content()` memakai scope `published()` untuk event, tetapi `LandingController::event()` hanya memakai `active()`. Event draft aktif dapat diminta secara publik bila slug diketahui. [LandingController.php](../app/Http/Controllers/Api/V1/LandingController.php) [LandingEventController.php](../app/Http/Controllers/Api/V1/Cms/LandingEventController.php) | Samakan filter published dan aturan waktu publikasi; test endpoint anonim untuk draft/published/inactive. |
| PUB-03 / **Medium** | WARNING | `LandingPage` tidak menampilkan loading/error state query aggregate. Beberapa section memakai konten statis saat array CMS kosong, sehingga kegagalan request atau konten yang sengaja dikosongkan dapat terlihat sebagai fallback valid dan CMS tidak sepenuhnya mengontrol tampilan. [LandingPage.jsx](../frontend/src/pages/LandingPage.jsx) [HeroSection.jsx](../frontend/src/components/landing/sections/HeroSection.jsx) [ServicesSection.jsx](../frontend/src/components/landing/sections/ServicesSection.jsx) [NewsSection.jsx](../frontend/src/components/landing/sections/NewsSection.jsx) | Bedakan loading, error, empty, dan fallback; gunakan fallback hanya untuk konfigurasi awal eksplisit. |
| CMS-04 / **Medium** | FAIL | Form hero menawarkan `video_url` sebagai pengganti gambar tetapi section publik hanya memetakan/render gambar latar. Nilai tersimpan namun tidak terlihat visitor. [CmsHeroSlidesPage.jsx](../frontend/src/pages/cms/CmsHeroSlidesPage.jsx) [HeroSection.jsx](../frontend/src/components/landing/sections/HeroSection.jsx) | Implementasikan rendering video aman dengan poster/fallback/reduced-motion atau hilangkan field yang belum didukung. |
| CMS-05 / **Medium** | FAIL | Setting SEO menyimpan relasi OG image, tetapi head effects tidak membuat meta `og:image` atau `twitter:image`. Preview saat share kehilangan gambar meskipun admin mengisi field. [CmsSeoSettingsPage.jsx](../frontend/src/pages/cms/CmsSeoSettingsPage.jsx) [LandingPage.jsx](../frontend/src/pages/LandingPage.jsx) | Render absolute URL image ke meta tag dan verifikasi crawler; pertimbangkan SSR/prerender untuk crawler tanpa JavaScript. |
| CMS-06 / **Medium** | WARNING | UI gallery item hanya punya tambah, reorder, hapus meski API client/backend menyediakan update. Caption dan URL video tidak dapat diedit tanpa menghapus/rebuat item. [CmsGalleryAlbumsPage.jsx](../frontend/src/pages/cms/CmsGalleryAlbumsPage.jsx) [estateApi.js](../frontend/src/services/estateApi.js) | Tambahkan aksi edit dengan validasi untuk item image/video, atau hapus endpoint update bila sengaja tidak didukung. |
| DATA-01 / **Medium** | WARNING | Validasi referensi media memakai `exists:media_assets,id`, sementara `MediaAsset` soft-delete. ID media soft-deleted dapat lolos validasi tetapi relasi tidak akan ter-resolve. [MediaAsset.php](../app/Models/MediaAsset.php) [MediaController.php](../app/Http/Controllers/Api/V1/MediaController.php) [SiteSettingController.php](../app/Http/Controllers/Api/V1/Cms/SiteSettingController.php) | Gunakan rule yang mengecualikan soft-deleted asset dan test pada seluruh foreign key CMS. |
| DATA-02 / **Medium** | WARNING | `HasOrder::moveOrder()` memilih sibling tanpa filter `is_active`, meskipun dokumentasi menyebut sibling aktif. Reorder dapat menukar urutan entri nonaktif dan aktif. [HasOrder.php](../app/Models/Concerns/HasOrder.php) | Tetapkan aturan reorder konsisten, sesuaikan query, dan test batas atas/bawah serta sibling nonaktif. |
| DATA-03 / **Low** | WARNING | Uniqueness slug article/event/album dicek sebelum write pada aplikasi; migration event/article hanya memakai index biasa. Request bersamaan dapat menghasilkan slug duplikat dan hasil detail tidak deterministik. [LandingEventController.php](../app/Http/Controllers/Api/V1/Cms/LandingEventController.php) [migration landing events/articles](../database/migrations/2026_07_25_000007_create_landing_events_and_articles_tables.php) | Tambah unique index (dengan aturan soft-delete yang sesuai), tangani duplicate-key menjadi validation error, dan samakan album. |
| PERF-01 / **Low** | WARNING | Parameter `per_page` diteruskan ke `paginate()` tanpa batas atas pada beberapa collection/media index. Admin dapat meminta payload sangat besar dan meningkatkan query, serialisasi, serta memori. [HeroSlideController.php](../app/Http/Controllers/Api/V1/Cms/HeroSlideController.php) [MediaController.php](../app/Http/Controllers/Api/V1/MediaController.php) | Validasi integer dengan batas, misalnya 100; cek semua collection dan ukur query/payload di staging. |
| PERF-02 / **Low** | WARNING | `LandingController::content()` meng-cache aggregate forever dan menyelesaikan statistik dengan tiga query count per request. Controller mutations yang diperiksa menghapus cache, tetapi jalur lain seperti seeder/direct model writes belum dijamin. [LandingController.php](../app/Http/Controllers/Api/V1/LandingController.php) [LandingContentCache.php](../app/Support/LandingContentCache.php) | Uji invalidasi semua jalur mutasi; pertimbangkan observer/domain service. Ukur latency dan query count sebelum optimasi statistik. |
| DATA-04 / **Low** | WARNING | `SiteSetting::current()` dan singleton lain memakai `firstOrCreate`; endpoint GET publik dapat membuat baris default bila database belum di-seed. GET menjadi mutatif dan dapat menimbulkan race pada instalasi baru. [LandingController.php](../app/Http/Controllers/Api/V1/LandingController.php) [SiteSetting.php](../app/Models/SiteSetting.php) | Seed singleton saat deployment atau sediakan fallback read-only; pastikan constraint singleton di database. |
| UI-01 / **Low** | NOT TESTED | Drawer collection/gallery memiliki lebar tetap 640/520/560px dan beberapa action hanya ikon. Lint/build tidak memvalidasi overflow, keyboard, accessible name, atau ukuran sentuh. [CmsCollectionPage.jsx](../frontend/src/pages/cms/CmsCollectionPage.jsx) [CmsGalleryAlbumsPage.jsx](../frontend/src/pages/cms/CmsGalleryAlbumsPage.jsx) | Uji viewport 320/375/768px, keyboard, focus order, screen reader, kontras, dan tabel horizontal scroll. Buat drawer responsif dan beri label aksi ikon. |

## Authentication, Authorization, dan API

- Halaman `/admin/cms/...` dibungkus `Protected` dengan permission `landing-cms.manage`.
- Grup API `/api/v1/cms/...` memakai `permission:landing-cms.manage` dan berada di dalam grup `auth:sanctum`, `single-session`, `audit`, `active-user`.
- Route landing content, article, event, gallery album, dan identity bersifat publik tanpa autentikasi. Filter publik harus konsisten dengan status publish, khususnya event.
- Permission CMS berupa satu catch-all, bukan granular view/create/update/delete. Ini mungkin sesuai kebutuhan, tetapi memperbesar dampak bila akun CMS disalahgunakan.
- Tidak dilakukan request langsung tanpa token, dengan role tanpa permission, token tidak aktif, atau akses silang role untuk setiap mutasi. Penegakan runtime diklasifikasikan `WARNING`, bukan PASS.

## Integrasi Database, Cache, dan Storage

- Model/migration ditemukan untuk media, singleton settings (header/about/contact/footer/SEO/general), taxonomy, collection (hero/services/features/statistics/testimonials/partners/FAQ/nav/social), gallery, events, dan articles.
- Collection API menghasilkan envelope `success/message/data/meta`; ketidaksesuaian pembacaan envelope di frontend menjadi akar bug media dan kategori.
- Mutasi CMS yang diperiksa memanggil `LandingContentCache::forget()`. Cache menyimpan payload JSON-normalized untuk kompatibilitas serialisasi. Cache invalidation per resource belum memiliki coverage test terisolasi.
- Media disimpan pada disk publik di `public/storage`; service menyimpan original dan variasi WebP. Penghapusan mengecek FK pada daftar tabel sebelum menghapus file dan soft-delete record. Upload/deletion/failure storage belum diuji langsung.
- Pemeriksaan tidak menjalankan migrasi, seeder manual, endpoint mutasi, atau perubahan database aplikasi. PHPUnit mengonfigurasi SQLite `:memory:`; suite penuh sendiri memanggil seeder dan memiliki potensi efek samping storage, sehingga seluruh test tidak dinyatakan bebas efek samping.

## Hasil Pengujian

| Pemeriksaan | Hasil | Rincian |
|---|---|---|
| `php artisan route:list --path=cms` | PASS | 85 route CMS terdaftar, mencakup settings, media, collection CRUD/reorder, gallery albums/items. Tidak membuktikan request berhasil. |
| `npm --prefix frontend run lint` | WARNING | Exit sukses, 0 error dan 41 warning repo-wide. Di area CMS ada Fast Refresh export warnings pada `CmsImageField.jsx` dan `renderCmsField.jsx`; warning lain tersebar di non-CMS. |
| `npm --prefix frontend run build` | PASS dengan warning | Vite build selesai. Chunk terbesar sekitar 1,338.43 kB minified (423.77 kB gzip), di atas ambang warning 500 kB. Build bukan uji API runtime. |
| `SiteIdentityFaviconTest.php` | PASS | 2 test lulus: fallback favicon null dan prioritas favicon SEO terhadap logo header. |
| `php artisan test` (suite penuh) | FAIL | 575 test terlapor: 150 passed, 425 failed, 1,254 assertions; durasi 765.53 detik. Log menunjukkan `QueryException`/`UNIQUE constraint failed` ketika `DatabaseSeeder` menjalankan `BillingSeeder` (upsert konflik `unit_id/year/month`). Kegagalan ini tidak dikaitkan dengan CMS tanpa analisis tiap failure; akar dan baseline belum ditetapkan. |
| CRUD CMS end-to-end, upload, permissions, browser/responsive | NOT TESTED | Tidak ada suite frontend CMS; tidak dilakukan login/UI API mutasi atau upload langsung. Test tambahan yang memanggil seeder besar tidak dijalankan terpisah untuk menghindari efek samping storage. |

Build mengganti aset di `frontend/dist`; aset yang dihasilkan pemeriksaan tersebut dikembalikan/dibersihkan. Tidak ada perubahan kode atau database aplikasi yang terdeteksi setelah pemeriksaan. File media publik yang sudah ada tidak diubah atau dibersihkan.

## Coverage Otomatis dan Rekomendasi Test

Coverage yang ditemukan terbatas pada serialisasi cache landing dan identity/favicon. Tidak ditemukan test CMS khusus untuk CRUD resource, validasi, permission, upload, nested gallery items, reorder, draft visibility, atau invalidasi cache per mutation.

Urutan test yang direkomendasikan:

1. Tambahkan test Laravel terisolasi dengan `RefreshDatabase`, `Storage::fake('public')`, `Http::fake()` bila relevan, dan tanpa `DatabaseSeeder` global untuk guest/unauthorized/authorized access pada endpoint CMS.
2. Uji CRUD dan validasi server untuk setiap tipe collection dan singleton settings; verifikasi DB, audit log, dan cache invalidation.
3. Uji event draft tidak bisa diakses publik; uji artikel/gallery inactive/draft sesuai aturan publikasi.
4. Uji media invalid/valid, ekstensi hasil simpan, ukuran, MIME, soft delete, media masih digunakan, dan media terhapus sebagai FK.
5. Tambahkan React component/API contract tests untuk pagination, category selectors, error/loading states, contact form, hero video, SEO image, dan edit gallery item.
6. Jalankan browser smoke test desktop/mobile dengan akun yang punya/tidak punya permission; verifikasi upload memakai storage fake/staging, bukan data produksi.
7. Pisahkan penyebab 425 kegagalan suite penuh dengan rerun satu test class gagal dan membandingkan `DatabaseSeeder`/`BillingSeeder` terhadap dukungan SQLite. Jangan mengubah database produksi untuk mengatasi konflik seed.

## Prioritas Pengerjaan

1. **Critical sebelum rilis publik**: tinjau ulang eksekusi JS bebas (`SEC-01`) dan amankan ekstensi upload sesuai konfigurasi deployment (`SEC-02`). Tidak ditemukan bukti eksploitasi berjalan, tetapi risiko perlu ditutup sebelum menerima konten operator CMS.
2. **High**: perbaiki kontrak pagination media/kategori; tambahkan API gallery detail; hilangkan klaim sukses form kontak sampai pengiriman nyata tersedia; samakan filter publik event dengan publish status.
3. **Medium**: dukung video hero dan OG image, perbaiki empty/error/fallback behavior, lengkapi edit gallery item, dan tutup validasi referensi media/reorder.
4. **Low**: batas pagination, unique constraint slug, strategi cache invalidation/GET singleton, pemecahan chunk frontend, serta audit responsive/accessibility.
5. Sebelum menyatakan siap digunakan, buat automated test CMS yang terisolasi dan selesaikan investigasi 425 kegagalan suite penuh.

## Batasan Audit

Audit ini memeriksa source, route registration, lint/build, dan test yang dijalankan. Tidak ada perubahan kode aplikasi atau database yang dilakukan. Tidak ada pengujian penetrasi, pemeriksaan deployment web server/CSP, pengujian browser interaktif, pemanggilan endpoint yang mengubah data, atau validasi terhadap database produksi. Status `PASS` terbatas pada pemeriksaan spesifik yang disebutkan, bukan sertifikasi seluruh aplikasi.