# Component Catalog (Wajib Dipakai Ulang)

> Prinsip: kalau kebutuhanmu ada di tabel ini, pakai yang ini. Jangan bikin tandingan.

## A. Layout & Navigasi

| Komponen | Ganti Blade apa | Pakai di |
|---|---|---|
| `AppLayout.vue` | `template.blade.php` + `components/nav` + `components/breadcumb` + `#notif` | Semua `Pages/*` |
| `Breadcrumb.vue` | `components/breadcumb.blade.php` (typo lama) | Murni frontend, tanpa history/localStorage. Props: `items` (`{label,href?,current?}`), `homeHref` (`/`), `showHome`. Separator `ChevronRight` + ikon `House`, item aktif = `span aria-current`. Isi default dari `lib/breadcrumbs.js` (`resolveBreadcrumbs({url, title})` → peta label index + fallback humanize, ID numerik diabaikan) via `PageHeader`; prop `breadcrumbs` di `PageHeader` hanya untuk override eksplisit. Backend Inertia tidak kirim breadcrumb (`App\Services\Breadcrumb` hanya untuk Blade print/export yang belum migrasi). |
| `PageHeader.vue` | `.card-header.d-flex` + breadcrumb | Breadcrumb + aksi kanan (Tambah/Export/Filter). Tanpa judul/deskripsi (judul = crumb terakhir). Prop `title` tetap wajib (sumber label crumb via resolver). |
| `TableToolbar.vue` | Blok filter + search mentah per page | Wajib untuk semua halaman list: search SELALU terlihat (bukan di dalam filter) + tombol filter ikon-saja sejajar Refresh (default TERSEMBUNYI, badge `activeCount` tanpa search, Reset bawaan di panel). Slot: default = aksi tabel (Refresh), `#filters` = `FormField` filter tambahan, `#filterActions` = aksi khusus (mis. Terapkan). Tanpa `#filters` → tombol filter otomatis hilang. |
| `FilterPanel.vue` | — | Dihapus (digantikan `TableToolbar`, ADR-011). `FilterBar.vue` tetap deprecated, hanya kompatibilitas. |
| `FilterBar.vue` | `.input-group` search + select status di header card | Deprecated untuk page baru — pakai `FilterPanel`. Dipertahankan hanya untuk kompatibilitas. |
| `lib/menuIcons.js` | `data-lucide` + `lucide.createIcons()` di Blade | Registry ikon dinamis (string → komponen). Tambah ikon baru = named import di file ini, bukan `icons` map. |
| `LabelToolTabs.vue` | Navigasi silang antar alat label | Tanpa props (tab aktif dari URL Inertia). Gaya `ModalTabs` tapi isi `Link`: Dus / AKL Unit / AKL Kemasan / Kartu Stok / Print Label. Dipakai di 5 page label, di bawah `PageHeader`. |
| `SuhuToolTabs.vue` | Navigasi silang antar form suhu/pembersihan | Tanpa props (tab aktif dari URL Inertia). Isi `Link`: Form Ruangan / Pembersihan Palet. Dipakai di `Pages/Suhu` + `Pages/Palet`, di bawah `PageHeader`. |

## B. Data (inti anti-duplikasi)

| Komponen | Spesifikasi |
|---|---|
| `DataTable.vue` | Wrapper `@tanstack/vue-table` dengan dua mode. Props: `mode ('server'\\|'client')`, `query (useTableQuery)` untuk server / `table (useClientTable)` untuk client, `columns`, `rowKey`, `selectable`, `actions`. Fitur baku dua mode: skeleton loading, `EmptyState`, pagination ikon 4 tombol (`ChevronsLeft` awal + `ChevronLeft` + `Halaman X dari Y` + `ChevronRight` + `ChevronsRight` akhir, tanpa nomor ellipsis), per-page `[10,25,50,100]`, info `Menampilkan A–B dari C`, seleksi massal (pengganti `multiCheck()` + `chk-parent`), slot `cell-*`. Dilarang pagination custom bernomor di `Pages/`. |
| `TablePagination.vue` | Dipakai di dalam `DataTable`, dilarang dipakai langsung di `Pages/`.
| `useClientTable.js` | Pasangan `useTableQuery` untuk mode client (pengganti `serverSide: false` + `table.search().draw()`). Fetch sekali per konteks filter (mis. lokasi stock), sisanya paging/search/sort lokal. |
| `SearchableSelect.vue` | Pengganti Select2. Wajib searchable + async (`useSearchable`). Lihat `frontend-standards.md §4`. |
| `MultiSelect.vue` | Pengganti `<select multiple>` (mis. filter lokasi Stock). Props: `modelValue[]`, `options`, `placeholder`. Fitur: searchable lokal, checkbox, badge `N dipilih`, Pilih semua/Hapus/Tutup. |
| `FormField.vue` | Label + slot input + error. Props: `label`, `error`, `hint`, `required`. Semua field form DAN filter wajib dibungkus ini. |
| `StatusBadge.vue` | Pengganti badge status acak. Props: `status`. Map warna + ikon Lucide terpusat. Tambah status baru = edit file ini, bukan di page. |
| `EmptyState.vue` | Props: `icon`, `title`, `message`, `action`. Dipakai tabel kosong, hasil search nol, error fetch. |
| `DatePicker.vue` | Satu picker project-wide (pengganti flatpickr mentah). Format tampil `d M Y`, emit `Y-m-d`. Butuh jam → `DateTimePicker.vue` (kalender + jam, v-model `YYYY-MM-DDTHH:mm`, emit `change`). |
| `FileInput.vue` | Input file tunggal dropzone (ekstrak pola `Pages/Akl/Form.vue`): tarik-&-letakkan / klik / keyboard, validasi `accept` + `maxSize` (toast via `useToast`), chip file terpilih (nama + ukuran + hapus). Props: `v-model` (`File\|null`), `accept`, `acceptLabel`, `maxSize` (default 20MB), `disabled`. Dipakai PestControl; Akl/AtkImport/ProductImage masih inline dan boleh migrasi bertahap ke komponen ini. |

## C. Interaksi

| Komponen / Composable | Ganti fungsi Blade | Aturan |
|---|---|---|
| `AppModal.vue` | `vendor/modal.blade.php` dkk + `.modal-content` | Ukuran `sm/md/lg/xl`, fokus trap, tutup via Esc/X, footer baku Batal + Simpan. Modal berisi aksi/form WAJIB `persistent` (klik backdrop + Esc tidak menutup, cegah konteks hilang karena klik nyasar); modal info murni boleh tidak. Interaksi `ConfirmDialog` tidak menutup modal pemilik. |
| `AuthModal.vue` | `components/auth.blade.php` + `#authModal` | Dibuka dari tombol Login di `AppLayout` + otomatis saat API 401 (interceptor `lib/axios.js` via `useAuthModal`). Sukses → `router.reload()`. |
| `NotifModal.vue` | `components/notif-modal.blade.php` + `#notifModal` | Dibuka dari tombol lonceng. Status via `StatusBadge`, aksi: Aktifkan/Tes Lokal/Tes FCM/Broadcast (broadcast hanya bila login). Hasil inline di modal, bukan toast. |
| `useAuthModal()` | `$('#authModal').modal('show')` global | Singleton `isOpen` — satu-satunya cara membuka modal login dari mana saja (termasuk interceptor 401). |
| `ConfirmDialog.vue` + `useConfirm()` | `confirmation()` iziToast | `await confirm({...})`, tone destructive untuk hapus. Selalu di atas modal (`z-[150]`, tangga: modal 50 < block 100 < confirm 150 < panel SearchableSelect 200); Esc = Batal. |
| `useToast()` (`vue-sonner`) | `show_message()`, `danger()`, `success()` | Satu-satunya cara toast. Jangan panggil `iziToast` langsung. `vue-sonner` hanya boleh diimpor di 2 file: `composables/useToast.js` (bungkus `success/error/warning/info` + `duration 4000` + `closeButton`) dan `AppLayout.vue` (`Toaster`). `lib/axios.js`, `lib/export.js`, dan semua `Pages/` WAJIB lewat `useToast()`. Dilarang `window.alert`, `toast` langsung dari `vue-sonner` di luar 2 file itu. |
| `useBlock()` + `BlockOverlay` | `bloc()/unbloc()`, `$.blockUI` | Overlay global (mount sekali di `AppLayout`, dilarang per-page). Axios: `block: true` per request user tanpa indikator inline; non-axios: `withBlock()`. Jangan block autocomplete/polling. |
| `useTableQuery.js` | `loadData()` + `renderPagination()` manual (`alamat`, `do`) | Mode server: state page/per_page/search/sort/filter, cancel request basi, sinkron URL. |
| `lib/export.js` | Tombol `copy`/`csv` DataTables + `btn-copy-row`/`btn_copy_lot` | `copyRows(rows)` (clipboard TSV) + `copyText(text)` (string mentah, mis. `code\tname` per baris atau summary textarea) + `downloadCsv(filename, rows)`. Hanya mode client. Mode server lewat endpoint backend. |
| `useSearchable.js` | `$.ajax` di dalam Select2 | Debounce 300ms, minimum 1 huruf untuk async besar. |
| `lib/axios.js` | `$.ajaxSetup` + `ajaxSend/ajaxComplete` | Instance tunggal, error mapping ke toast + form. 401 → buka `AuthModal` (kecuali request `auth/verify` sendiri). |
| `lib/fcm.js` | `components/notif.blade.php` (init + `refreshFcmToken` + `test_notif`) | Init FCM sekali (`initFcm(config)` dari shared props `firebase`), tanpa emoji. Config dishare backend, bukan hardcode. |
| `lib/format.js` | Helper tanggal/angka di Blade | `formatDate`, `formatNumber`, `formatBerat`, `truncate`. |
| `lib/odoo.js` | Render kolom khas Odoo (`_app.blade.php` 9 modul) | `odooName`, `truncate`, `formatQtyUS`/`formatQtyID`, `formatOdooDate`, `formatExpDate`, `getCode`, `getDesc`, `isPrinted`. Satu-satunya sumber — lihat `frontend-standards.md §7`. |

## D. shadcn-vue (`components/ui/`, hasil CLI)

`button`, `input`, `textarea`, `label`, `badge`, `dialog`, `alert-dialog`, `popover`, `command`, `select`, `calendar`, `table`, `pagination`, `dropdown-menu`, `tooltip`, `sonner`, `skeleton`, `checkbox`, `tabs`. Dilarang edit manual; kustomisasi via `design-system.md` + `StatusBadge`/`FormField`.

## E. Kapan Boleh Bikin Baru

1. Tidak ada di katalog + dipakai ≥2 page → buat di `components/` + daftarkan di file ini.
2. Dipakai 1 page saja → taruh di `Pages/<Modul>/partials/`, bukan `components/`.
3. Setiap komponen baru wajib: props terdokumentasi, contoh pakai, state loading + kosong + error.
