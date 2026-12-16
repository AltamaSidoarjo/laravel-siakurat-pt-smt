# Dokumentasi Modul Pembelian — Pembayaran

## Ringkasan Modul

Modul **Pembayaran Pembelian** digunakan untuk:

1. mencatat pembayaran atas satu atau lebih invoice pembelian (faktur pembelian),
2. menampilkan daftar pembayaran per periode, supplier, dan akun bank (DataTables) serta mengekspornya ke CSV,
3. menampilkan **Rekap Pembayaran Pembelian** beserta rincian fakturnya dalam satu halaman berkonsep accordion (lazy-load), lengkap dengan pencarian teks hingga ke nomor faktur dan ekspor ke **Excel (`.xlsx`)** dengan fitur Excel Row Grouping,
4. mengubah dan menghapus pembayaran,
5. mencetak bukti pembayaran,
6. menyediakan API daftar invoice pembelian yang belum lunas per supplier,
7. menyinkronkan setiap perubahan ke **Buku Besar** dan memperbarui `sudah_terbayar` faktur.

Implementasi utama:

- `routes/web.php`
- `app/Http/Controllers/Pembelian/PembayaranPembelianController.php`
- `app/Http/Requests/Pembelian/PembayaranPembelianFilterRequest.php`
- `app/Http/Requests/Pembelian/StorePembayaranPembelianRequest.php`
- `app/Http/Requests/Pembelian/UpdatePembayaranPembelianRequest.php`
- `app/Services/Pembelian/PembayaranPembelianService.php`
- `app/Services/Pembelian/PembayaranPembelianRekapExportService.php`
- `app/Services/Pembelian/InvoicePembelianService.php`
- `app/Services/Bukubesar/BukuBesarService.php`
- `app/Models/PembayaranPembelian.php`, `app/Models/PembayaranPembelianRinci.php`,
  `app/Models/FakturPembelian.php`, `app/Models/Supplier.php`, `app/Models/Coa.php`

## Entry Point / API

| Method | Path | Route Name | Controller Method | Izin |
| --- | --- | --- | --- | --- |
| `GET` | `/pembelian/pembayaran` | `pembelian.pembayaran.index` | `index()` | view |
| `GET` | `/pembelian/pembayaran/load-data` | `pembelian.pembayaran.load-data` | `loadData()` | view |
| `GET` | `/pembelian/pembayaran/export-csv` | `pembelian.pembayaran.export-csv` | `exportCsv()` | view |
| `GET` | `/pembelian/pembayaran/rekap` | `pembelian.pembayaran.rekap` | `rekap()` | view |
| `GET` | `/pembelian/pembayaran/rekap/export-excel` | `pembelian.pembayaran.rekap.export-excel` | `exportRekapExcel()` | view |
| `GET` | `/pembelian/pembayaran/rekap/rincian-bulk` | `pembelian.pembayaran.rekap.rincian-bulk` | `rekapRincianBulk()` | view |
| `GET` | `/pembelian/pembayaran/rekap/{pembayaranPembelian}/rincian` | `pembelian.pembayaran.rekap.rincian` | `rekapRincian()` | view |
| `GET` | `/pembelian/pembayaran/{pembayaranPembelian}/print` | `pembelian.pembayaran.print` | `print()` | view |
| `GET` | `/pembelian/pembayaran/api/invoice-by-supplier` | `pembelian.pembayaran.api.invoice-by-supplier` | `apiGetInvBySupplier()` | view |
| `GET` | `/pembelian/pembayaran/create` | `pembelian.pembayaran.create` | `create()` | create |
| `POST` | `/pembelian/pembayaran` | `pembelian.pembayaran.store` | `store()` | create |
| `GET` | `/pembelian/pembayaran/{pembayaranPembelian}/edit` | `pembelian.pembayaran.edit` | `edit()` | update |
| `PUT` | `/pembelian/pembayaran/{pembayaranPembelian}` | `pembelian.pembayaran.update` | `update()` | update |
| `DELETE` | `/pembelian/pembayaran/{pembayaranPembelian}` | `pembelian.pembayaran.destroy` | `destroy()` | delete |

## Validasi Request

`PembayaranPembelianFilterRequest` (digunakan pada `index`, `loadData`, `exportCsv`, `rekap`, `rekapRincianBulk`, dan `exportRekapExcel`):

- `startDate`, `endDate`: format `Y-m-d` (`endDate >= startDate`); opsional pada tampilan halaman (default awal bulan s.d. hari ini) dan wajib pada endpoint ekspor CSV/Excel,
- `supplierIds`: array opsional; setiap elemen integer unik yang terdaftar di `supplier.id`,
- `akunBankIds`: array opsional; setiap elemen integer unik yang terdaftar di `coa.id`,
- `search`: string opsional maks 150 karakter (digunakan pada tampilan Rekap & bulk rincian; dikecualikan pada `loadData` karena DataTables mengirimkan `search` sebagai array; diabaikan saat Export Excel).

`StorePembayaranPembelianRequest` / `UpdatePembayaranPembelianRequest`:

- `supplier_id` wajib, ada di `supplier`,
- `akun_bank_id`, `akun_hutang_id` wajib, ada di `coa`,
- `akun_potongan_admin_id` opsional, ada di `coa`,
- `nomer_pembayaran` wajib, maks 50, unik pada `pembayaran_pembelian` (ignore diri sendiri saat update),
- `tanggal` wajib,
- `total_bayar` wajib numerik `>= 0`,
- `potongan_admin` opsional numerik `>= 0`,
- `keterangan` opsional maks 255,
- `rincian` wajib array minimal 1; tiap baris `faktur_pembelian_id` (ada di `faktur_pembelian`),
  `nominal_bayar` numerik `>= 0`, dan `check` opsional.

Validasi tambahan (`after`):

- minimal satu faktur dicentang (`check`),
- setiap faktur terpilih wajib berelasi dengan `supplier_id` yang dipilih (mencegah manipulasi faktur antar-supplier),
- nominal bayar pada tiap faktur tidak boleh melebihi sisa tagihan (`grandtotal - sudah_terbayar`) dengan batas toleransi pembulatan integer Rupiah (`max(sisaTagihan, round(sisaTagihan))`) agar faktur berdesimal sen dari SIMRS dapat dilunasi secara bulat; pada skenario edit/update, sisa tagihan memperhitungkan alokasi nominal bayar lama pada pembayaran ini,
- `total_bayar` harus sama dengan total nominal rincian tercentang,
- bila `potongan_admin > 0`, `akun_potongan_admin_id` wajib,
- `potongan_admin` tidak boleh lebih besar dari `total_bayar`.

## Alur 1: Daftar & Ekspor CSV

```mermaid
flowchart TD
    A["GET /pembelian/pembayaran"] --> B["index() (filter tanggal, Supplier, Akun Bank)"]
    B --> C["Render view pembelian.pembayaran.index + tombol Rekap Pembayaran"]
    C --> D["DataTable /load-data -> getIndexQuery() (with supplier, akunBank, akunPotonganAdmin)"]
    D --> E["Format tanggal, supplier_display, akun_bank_display, nominalBankKeluar, potongan_admin"]
    E --> F["DataTables JSON (+ nomer_link, print_link)"]
    C --> G["Export CSV -> streamCsvExport() sesuai filter aktif (Nominal Bank Keluar)"]
    C --> H["Klik Rekap Pembayaran -> /pembelian/pembayaran/rekap (warisi filter)"]
```

## Alur 2: API Invoice per Supplier

```mermaid
flowchart TD
    A["GET /api/invoice-by-supplier?id="] --> B["apiGetInvBySupplier()"]
    B --> C["getSupplierOptions()->firstWhere('id')"]
    C --> D{"Supplier ditemukan?"}
    D -- Tidak --> E["abort(404)"]
    D -- Ya --> F["getAvailableInvoicesBySupplier(id)"]
    F --> G["response()->json(supplier + faktur belum lunas)"]
```

`getAvailableInvoicesBySupplier()` mengambil faktur supplier yang masih outstanding
(`FLOOR(grandtotal) > FLOOR(sudah_terbayar)`; pada SQLite pakai CAST INTEGER) dan `status_proses`
bukan `'1'` (atau null).

## Alur 3: Buat / Ubah + Sinkronisasi

```mermaid
flowchart TD
    A["Submit form create/edit"] --> B["Store/Update Request (validasi + after)"]
    B --> C["Controller store()/update() -> DB::transaction"]
    C --> D{"Update?"}
    D -- Ya --> E["decreaseSudahTerbayar(rincian lama) + hapus rincian lama"]
    D -- Tidak --> F["(lewati)"]
    E --> G["Simpan/Update header pembayaran_pembelian"]
    F --> G
    G --> H["extractSelectedRincian() (hanya baris tercentang)"]
    H --> I["rincian()->createMany()"]
    I --> J["InvoicePembelianService::increaseSudahTerbayar()"]
    J --> K["BukuBesarService::syncFromPembayaranPembelian()"]
    K --> L["LogAktifitasService::log('Pembayaran Pembelian', ...)"]
    L --> M["Redirect index (atau print bila submit_action=save-print)"]
```

### Algoritma

1. `PembayaranPembelianService` membungkus mutasi dalam `DB::transaction` secara atomik (all-or-nothing).
2. Service menjalankan validasi domain (`validateInvoices`) untuk memverifikasi kepemilikan faktur terhadap supplier dan saldo tagihan.
3. Pada update: `decreaseSudahTerbayar()` rincian lama lalu hapus rincian lama.
4. Service menyimpan/memperbarui header, lalu menyimpan hanya rincian **tercentang**.
5. `increaseSudahTerbayar()` menaikkan `sudah_terbayar` pada faktur terkait.
6. `syncFromPembayaranPembelian()` menulis buku besar: Hutang `D = total_bayar`,
   Bank `K = total_bayar − potongan_admin`, dan akun potongan admin `K` bila ada.
7. Aktivitas dicatat via `LogAktifitasService::log()`.
8. `submit_action = save-print` mengarahkan ke halaman cetak.

## Alur 4: Hapus

```mermaid
flowchart TD
    A["DELETE /pembelian/pembayaran/{id}"] --> B["destroy() -> DB::transaction"]
    B --> C["PembayaranPembelianService::delete()"]
    C --> D["LogAktifitasService::log(delete)"]
    D --> E["BukuBesarService::deleteBySource('Pembayaran Pembelian', id)"]
    E --> F["decreaseSudahTerbayar(rincian)"]
    F --> G["rincian()->delete() + header->delete()"]
```

## Alur 5: Cetak

- `print()` memuat relasi (`supplier`, `akunBank`, `akunHutang`, `akunPotonganAdmin`,
  `rincian.fakturPembelian`) dan identitas cetak, lalu merender `pembelian.pembayaran.print`.

## Alur 6: Rekap Pembayaran Pembelian (Accordion & Export Excel)

```mermaid
flowchart TD
    A["GET /pembelian/pembayaran/rekap"] --> B["Validasi PembayaranPembelianFilterRequest"]
    B --> C["PembayaranPembelianService::getRekapRows() (filter tanggal, supplier, bank, search)"]
    C --> D["Render tabel accordion (default collapsed)"]
    D --> E["Klik tombol + pada baris -> GET /rekap/{id}/rincian (lazy-load & cache)"]
    D --> F["Klik Expand All / auto-expand search -> GET /rekap/rincian-bulk"]
    D --> G["Klik Export Excel -> GET /rekap/export-excel (tanpa search)"]
    G --> H["PembayaranPembelianRekapExportService::exportExcel() -> .xlsx 1 sheet Row Grouping"]
```

### Algoritma

1. Halaman Rekap mewarisi filter dari halaman Index (`startDate`, `endDate`, `supplierIds[]`, `akunBankIds[]`) dan menyediakan kotak pencarian teks (`search`) yang mencari pada `nomer_pembayaran`, `keterangan`, dan `nomer_faktur`.
2. Daftar pembayaran diurutkan `tanggal DESC, id DESC`, ditampilkan tanpa pagination dengan seluruh accordion default tertutup (`collapsed`) tanpa baris Grand Total di bawah tabel. Kolom `Jumlah Pembayaran` menampilkan **Nominal Bank Keluar** (`total_bayar - potongan_admin`).
3. Saat pengguna mengklik tombol `+`, rincian faktur dimuat secara lazy-load via `/pembelian/pembayaran/rekap/{id}/rincian` (diurutkan `tanggal_faktur ASC, nomer_faktur ASC`) dan disimpan di cache browser. Sub-tabel rincian hanya menampilkan `No. Faktur`, `Tanggal`, dan `Rincian Pembayaran` (tanpa kolom tambahan). Tombol **Expand All** memuat seluruh rincian dalam satu panggilan `/rekap/rincian-bulk`.
4. Bila `search` cocok dengan `nomer_faktur` pada rincian, accordion pembayaran terkait otomatis dibuka dan teks yang cocok disorot.
5. Baris **Potongan Admin** di dalam rincian hanya ditampilkan apabila `|potongan_admin| >= 0,005`, bernilai negatif dalam format **tanda kurung akuntansi** (mis. `(2.500,00)`), tepat sebelum baris **Total** (`subtotal rincian - potongan_admin` = **Nominal Bank Keluar**).
6. Tautan `Nomor` pembayaran membuka halaman Edit Pembayaran di tab baru (bila user memiliki izin `pembelian.pembayaran,update`), dan `No. Faktur` membuka Detail Invoice di tab baru (bila user memiliki izin `pembelian.invoice,view`).
7. **Export Excel (`.xlsx`)** melalui `PembayaranPembelianRekapExportService` hanya menerapkan filter tanggal, supplier, dan akun bank (mengabaikan `search`), menghasilkan 1 sheet mulai baris 1 dengan Excel Row Grouping (`outlineLevel = 1`, default expanded semua, `showSummaryBelow = false`), format angka akuntansi `#,##0.00_);(#,##0.00);0.00_)`, dan formula `=SUM(...)` pada baris `Total` tiap pembayaran (tanpa baris Grand Total di paling bawah).

## Fungsi yang Dipanggil

- `PembayaranPembelianController::index()/loadData()/exportCsv()/rekap()/rekapRincian()/rekapRincianBulk()/exportRekapExcel()/create()/store()/edit()/update()/destroy()/print()/apiGetInvBySupplier()`
- `PembayaranPembelianService::getIndexQuery()/getFilterSupplierOptions()/getFilterAkunBankOptions()/getRekapRows()/getRekapRincianPayload()/getRekapRincianBulkPayload()`
- `PembayaranPembelianService::getCoaOptions()/getSupplierOptions()/getAvailableInvoicesBySupplier()`
- `PembayaranPembelianService::create()/update()/delete()/extractSelectedRincian()/outstandingInvoiceCondition()`
- `PembayaranPembelianRekapExportService::exportExcel()`
- `PembayaranPembelian::nominalBankKeluar()/scopeBetweenDates()`
- `InvoicePembelianService::increaseSudahTerbayar()/decreaseSudahTerbayar()`
- `BukuBesarService::syncFromPembayaranPembelian()/deleteBySource()`
- `LogAktifitasService::log()`, `PreferensiPerusahaanService::getPrintIdentity()`
- `Coa::scopeSelectableTransaction()/scopeActiveLeaf()`
- Trait `StreamsCsvExport::streamCsvExport()/csvNumber()`

## Catatan Penting Bisnis

- Hanya baris faktur yang **dicentang** yang diproses menjadi rincian pembayaran.
- `total_bayar` (di database/form) = total rincian terpilih (pelunasan hutang, divalidasi).
- `potongan_admin > 0` mewajibkan `akun_potongan_admin_id`, dan tidak boleh melebihi `total_bayar`.
- Pada tampilan Index (DataTables & CSV), Rekap, dan Export Excel, kolom **Jumlah Pembayaran** menampilkan **Nominal Bank Keluar** (`total_bayar - potongan_admin`) agar konsisten dengan **Nominal Bank** di halaman Edit dan mutasi Kredit Bank pada Buku Besar.
- Pada tampilan Rekap & Export Excel, baris **Potongan Admin** hanya muncul jika nilainya tidak nol dengan nilai negatif dalam format tanda kurung akuntansi `(xxx,xx)` sehingga baris `Total` (`=SUM(...)`) selalu cocok 1:1 dengan `Jumlah Pembayaran` di baris header.
- Export Excel Rekap mengabaikan kata kunci pencarian teks (`search`) dan hanya mengikuti filter periode, supplier, dan akun bank.
- Pembayaran memperbarui `sudah_terbayar` faktur; update/hapus mengembalikan nilai lama dulu (decrease).
- Buku besar disinkronkan idempoten (`deleteBySource` di dalam `syncFrom*`).
- Opsi supplier pada form create hanya yang punya faktur belum lunas dan belum berstatus proses `'1'`, sedangkan opsi filter pada Index dan Rekap memuat seluruh supplier agar data historis tetap dapat difilter.
- Lihat [Pembelian — Invoice](pembelian-invoice.md) dan [Konvensi Buku Besar & COA](fondasi/konvensi-bukubesar-coa.md).
