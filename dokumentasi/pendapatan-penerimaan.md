# Dokumentasi Modul Pendapatan — Penerimaan

## Ringkasan Modul

Modul **Penerimaan Pendapatan** digunakan untuk:

1. mencatat penerimaan pembayaran atas satu atau lebih invoice pendapatan (faktur penjualan),
2. menampilkan daftar penerimaan per periode, penjamin, dan akun bank (DataTables) serta mengekspornya ke CSV,
3. menampilkan **Rekap Penerimaan Pendapatan** beserta rincian fakturnya dalam satu halaman berkonsep accordion (lazy-load), lengkap dengan pencarian teks hingga ke rincian pasien/faktur dan ekspor ke **Excel (`.xlsx`)** dengan fitur Excel Row Grouping,
4. mengubah dan menghapus penerimaan,
5. mencetak bukti penerimaan,
6. menyediakan API daftar invoice yang belum lunas per pelanggan,
7. menyinkronkan setiap perubahan ke **Buku Besar** dan memperbarui `sudah_terbayar` invoice.

Implementasi utama:

- `routes/web.php`
- `app/Http/Controllers/Pendapatan/PenerimaanPendapatanController.php`
- `app/Http/Requests/Pendapatan/PenerimaanPendapatanFilterRequest.php`
- `app/Http/Requests/Pendapatan/StorePenerimaanPendapatanRequest.php`
- `app/Http/Requests/Pendapatan/UpdatePenerimaanPendapatanRequest.php`
- `app/Services/Pendapatan/PenerimaanPendapatanService.php`
- `app/Services/Pendapatan/PenerimaanPendapatanRekapExportService.php`
- `app/Services/Pendapatan/InvoicePendapatanService.php`
- `app/Services/Bukubesar/BukuBesarService.php`
- `app/Models/PenerimaanPenjualan.php`, `app/Models/PenerimaanPenjualanRinci.php`,
  `app/Models/FakturPenjualan.php`, `app/Models/Pelanggan.php`, `app/Models/Coa.php`

## Entry Point / API

| Method | Path | Route Name | Controller Method | Izin |
| --- | --- | --- | --- | --- |
| `GET` | `/pendapatan/penerimaan` | `pendapatan.penerimaan.index` | `index()` | view |
| `GET` | `/pendapatan/penerimaan/load-data` | `pendapatan.penerimaan.load-data` | `loadData()` | view |
| `GET` | `/pendapatan/penerimaan/export-csv` | `pendapatan.penerimaan.export-csv` | `exportCsv()` | view |
| `GET` | `/pendapatan/penerimaan/rekap` | `pendapatan.penerimaan.rekap` | `rekap()` | view |
| `GET` | `/pendapatan/penerimaan/rekap/export-excel` | `pendapatan.penerimaan.rekap.export-excel` | `exportRekapExcel()` | view |
| `GET` | `/pendapatan/penerimaan/rekap/rincian-bulk` | `pendapatan.penerimaan.rekap.rincian-bulk` | `rekapRincianBulk()` | view |
| `GET` | `/pendapatan/penerimaan/rekap/{penerimaanPenjualan}/rincian` | `pendapatan.penerimaan.rekap.rincian` | `rekapRincian()` | view |
| `GET` | `/pendapatan/penerimaan/{penerimaanPenjualan}/print` | `pendapatan.penerimaan.print` | `print()` | view |
| `GET` | `/pendapatan/penerimaan/api/invoice-by-pelanggan` | `pendapatan.penerimaan.api.invoice-by-pelanggan` | `apiGetInvByPelanggan()` | view |
| `GET` | `/pendapatan/penerimaan/create` | `pendapatan.penerimaan.create` | `create()` | create |
| `POST` | `/pendapatan/penerimaan` | `pendapatan.penerimaan.store` | `store()` | create |
| `GET` | `/pendapatan/penerimaan/{penerimaanPenjualan}/edit` | `pendapatan.penerimaan.edit` | `edit()` | update |
| `PUT` | `/pendapatan/penerimaan/{penerimaanPenjualan}` | `pendapatan.penerimaan.update` | `update()` | update |
| `DELETE` | `/pendapatan/penerimaan/{penerimaanPenjualan}` | `pendapatan.penerimaan.destroy` | `destroy()` | delete |

## Validasi Request

`PenerimaanPendapatanFilterRequest` (digunakan pada `index`, `loadData`, `exportCsv`, `rekap`, `rekapRincianBulk`, dan `exportRekapExcel`):

- `startDate`, `endDate`: format `Y-m-d` (`endDate >= startDate`); opsional pada tampilan halaman (default awal bulan s.d. hari ini) dan wajib pada endpoint ekspor CSV/Excel,
- `pelangganIds`: array opsional; setiap elemen integer unik yang terdaftar di `pelanggan.id`,
- `akunBankIds`: array opsional; setiap elemen integer unik yang terdaftar di `coa.id`,
- `search`: string opsional maks 150 karakter (digunakan pada tampilan Rekap & bulk rincian; diabaikan saat Export Excel).

`StorePenerimaanPendapatanRequest` / `UpdatePenerimaanPendapatanRequest`:

- `pelanggan_id` wajib, ada di `pelanggan`,
- `akun_bank_id`, `akun_piutang_id` wajib, ada di `coa`,
- `akun_selisih_tarif_id` opsional, ada di `coa`,
- `nomer` wajib, maks 50, unik pada `penerimaan_penjualan` (ignore diri sendiri saat update),
- `tanggal` wajib,
- `jumlah_pembayaran` wajib numerik `>= 0`,
- `selisih_tarif` opsional numerik,
- `keterangan` opsional maks 255,
- `rincian` wajib array minimal 1; tiap baris `faktur_penjualan_id` (ada di `faktur_penjualan`),
  `nominal_bayar` numerik `>= 0`, dan `check` opsional.

Validasi tambahan (`after`):

- minimal satu faktur harus dicentang (`check`),
- setiap faktur terpilih wajib berelasi dengan `pelanggan_id` yang dipilih (pencegahan manipulasi ID faktur lintas pelanggan),
- nominal bayar pada tiap faktur tidak boleh melebihi sisa tagihan (`grandtotal - sudah_terbayar`) dengan batas toleransi pembulatan integer Rupiah (`max(sisaTagihan, round(sisaTagihan))`) agar faktur berdesimal sen dapat dilunasi secara bulat; pada skenario edit/update, sisa tagihan memperhitungkan alokasi nominal bayar lama pada penerimaan ini agar tidak tertolak palsu,
- `jumlah_pembayaran` harus sama dengan (total nominal rincian tercentang + `selisih_tarif`),
- bila `selisih_tarif` ≠ 0, `akun_selisih_tarif_id` wajib diisi.

## Alur 1: Daftar & Ekspor CSV

```mermaid
flowchart TD
    A["GET /pendapatan/penerimaan"] --> B["index() (filter tanggal, Penjamin, Akun Bank)"]
    B --> C["Render view pendapatan.penerimaan.index + tombol Rekap Penerimaan"]
    C --> D["DataTable /load-data -> getIndexQuery() (with pelanggan, akunBank)"]
    D --> E["Format tanggal, pelanggan_display, akun_bank_display, jumlah_pembayaran_display"]
    E --> F["DataTables::eloquent()->toJson()"]
    C --> G["Export CSV -> streamCsvExport() sesuai filter aktif"]
    C --> H["Klik Rekap Penerimaan -> /pendapatan/penerimaan/rekap (warisi filter)"]
```

## Alur 2: API Invoice per Pelanggan

```mermaid
flowchart TD
    A["GET /api/invoice-by-pelanggan?id="] --> B["apiGetInvByPelanggan()"]
    B --> C["getPelangganOptions()->firstWhere('id')"]
    C --> D{"Pelanggan ditemukan?"}
    D -- Tidak --> E["abort(404)"]
    D -- Ya --> F["getAvailableInvoicesByPelanggan(id)"]
    F --> G["response()->json(pelanggan + faktur belum lunas)"]
```

`getAvailableInvoicesByPelanggan()` mengambil faktur pelanggan yang `grandtotal <> sudah_terbayar`
dan `status_proses` bukan `3` (atau null).

## Alur 3: Buat / Ubah + Sinkronisasi

```mermaid
flowchart TD
    A["Submit form create/edit"] --> B["Store/Update Request (validasi + after)"]
    B --> C["Controller store()/update() -> DB::transaction"]
    C --> D{"Update?"}
    D -- Ya --> E["decreaseSudahTerbayar(rincian lama) + hapus rincian lama"]
    D -- Tidak --> F["(lewati)"]
    E --> G["Simpan/Update header penerimaan_penjualan"]
    F --> G
    G --> H["extractSelectedRincian() (hanya baris tercentang)"]
    H --> I["rincian()->createMany()"]
    I --> J["InvoicePendapatanService::increaseSudahTerbayar()"]
    J --> K["BukuBesarService::syncFromPenerimaanPendapatan()"]
    K --> L["LogAktifitasService::log('Penerimaan Pendapatan', ...)"]
    L --> M["Redirect index (atau print bila submit_action=save-print)"]
```

### Algoritma

1. `PenerimaanPendapatanService` membungkus mutasi dalam `DB::transaction` secara atomik (all-or-nothing).
2. Service menjalankan validasi domain (`validateInvoices`) untuk memverifikasi kepemilikan faktur dan saldo tagihan.
3. Pada update: `decreaseSudahTerbayar()` untuk rincian lama lalu hapus rincian lama sebelum menulis baru.
4. Service menyimpan/memperbarui header, lalu menyimpan hanya rincian yang **tercentang**
   (`extractSelectedRincian`).
5. `increaseSudahTerbayar()` menaikkan `sudah_terbayar` pada faktur terkait.
6. `syncFromPenerimaanPendapatan()` menulis buku besar: Bank `D = jumlah_pembayaran`,
   Piutang `K = jumlah_pembayaran − selisih_tarif`, dan akun selisih tarif `K/D` bila ada.
7. Aktivitas dicatat via `LogAktifitasService::log()`.
8. `submit_action = save-print` mengarahkan ke halaman cetak.

## Alur 4: Hapus

```mermaid
flowchart TD
    A["DELETE /pendapatan/penerimaan/{id}"] --> B["destroy() -> DB::transaction"]
    B --> C["PenerimaanPendapatanService::delete()"]
    C --> D["LogAktifitasService::log(delete)"]
    D --> E["BukuBesarService::deleteBySource('Penerimaan Pendapatan', id)"]
    E --> F["decreaseSudahTerbayar(rincian)"]
    F --> G["rincian()->delete() + header->delete()"]
```

## Alur 5: Cetak

- `print()` memuat relasi (`pelanggan`, `akunBank`, `akunPiutang`, `akunSelisihTarif`,
  `rincian.fakturPenjualan`) dan identitas cetak, lalu merender `pendapatan.penerimaan.print`.

## Alur 6: Rekap Penerimaan Pendapatan (Accordion & Export Excel)

```mermaid
flowchart TD
    A["GET /pendapatan/penerimaan/rekap"] --> B["Validasi PenerimaanPendapatanFilterRequest"]
    B --> C["PenerimaanPendapatanService::getRekapRows() (filter tanggal, penjamin, bank, search)"]
    C --> D["Render tabel accordion (default collapsed)"]
    D --> E["Klik tombol + pada baris -> GET /rekap/{id}/rincian (lazy-load & cache)"]
    D --> F["Klik Expand All / auto-expand search -> GET /rekap/rincian-bulk"]
    D --> G["Klik Export Excel -> GET /rekap/export-excel (tanpa search)"]
    G --> H["PenerimaanPendapatanRekapExportService::exportExcel() -> .xlsx 1 sheet Row Grouping"]
```

### Algoritma

1. Halaman Rekap mewarisi filter dari halaman Index (`startDate`, `endDate`, `pelangganIds[]`, `akunBankIds[]`) dan menyediakan kotak pencarian teks (`search`) yang mencari pada `nomer`, `keterangan`, `nomor_faktur`, `nomer_rekam_medis`, dan `nama_pasien`.
2. Daftar penerimaan diurutkan `tanggal DESC, id DESC`, ditampilkan tanpa pagination dengan seluruh accordion default tertutup (`collapsed`) tanpa baris Grand Total di bawah tabel.
3. Saat pengguna mengklik tombol `+`, rincian faktur dimuat secara lazy-load via `/pendapatan/penerimaan/rekap/{id}/rincian` (diurutkan `tanggal_faktur ASC, nomor_faktur ASC`) dan disimpan di cache browser. Tombol **Expand All** memuat seluruh rincian dalam satu panggilan `/rekap/rincian-bulk`.
4. Bila `search` cocok dengan rincian faktur (No. Faktur, No. RM, atau Pasien), accordion penerimaan terkait otomatis dibuka dan teks yang cocok disorot.
5. Baris **Selisih Tarif** di dalam rincian hanya ditampilkan apabila `|selisih_tarif| >= 0,005`, tepat sebelum baris **Total** (`subtotal rincian + selisih_tarif`). Nilai negatif ditampilkan menggunakan standar **tanda kurung akuntansi** (mis. `(250.000,00)`).
6. Tautan `Nomor` penerimaan membuka halaman Edit Penerimaan di tab baru (bila user memiliki izin `pendapatan.penerimaan,update`), dan `No. Faktur` membuka Detail Invoice di tab baru (bila user memiliki izin `pendapatan.invoice,view`).
7. **Export Excel (`.xlsx`)** melalui `PenerimaanPendapatanRekapExportService` hanya menerapkan filter tanggal, penjamin, dan akun bank (mengabaikan `search`), menghasilkan 1 sheet mulai baris 1 dengan Excel Row Grouping (`outlineLevel = 1`, default expanded semua, `showSummaryBelow = false`), format angka akuntansi `#,##0.00_);(#,##0.00);0.00_)`, dan formula `=SUM(...)` pada baris `Total` tiap penerimaan (tanpa baris Grand Total di paling bawah).

## Fungsi yang Dipanggil

- `PenerimaanPendapatanController::index()/loadData()/exportCsv()/rekap()/rekapRincian()/rekapRincianBulk()/exportRekapExcel()/create()/store()/edit()/update()/destroy()/print()/apiGetInvByPelanggan()`
- `PenerimaanPendapatanService::getIndexQuery()/getFilterPelangganOptions()/getFilterAkunBankOptions()/getRekapRows()/getRekapRincianPayload()/getRekapRincianBulkPayload()`
- `PenerimaanPendapatanService::getCoaOptions()/getPelangganOptions()/getAvailableInvoicesByPelanggan()`
- `PenerimaanPendapatanService::create()/update()/delete()/findById()/extractSelectedRincian()`
- `PenerimaanPendapatanRekapExportService::exportExcel()`
- `InvoicePendapatanService::increaseSudahTerbayar()/decreaseSudahTerbayar()`
- `BukuBesarService::syncFromPenerimaanPendapatan()/deleteBySource()`
- `LogAktifitasService::log()`, `PreferensiPerusahaanService::getPrintIdentity()`
- `Coa::scopeSelectableTransaction()`, `Pelanggan::scopeActive()`
- Trait `StreamsCsvExport::streamCsvExport()/csvNumber()`

## Catatan Penting Bisnis

- Hanya baris faktur yang **dicentang** yang diproses menjadi rincian pembayaran.
- `jumlah_pembayaran` = total rincian terpilih + `selisih_tarif` (divalidasi).
- `selisih_tarif` ≠ 0 mewajibkan `akun_selisih_tarif_id`.
- Pada tampilan Rekap & Export Excel, baris **Selisih Tarif** hanya muncul jika nilainya tidak nol (nilai negatif diformat dengan tanda kurung akuntansi `(xxx,xx)`) sehingga baris `Total` selalu konsisten dengan `Jumlah Pembayaran`.
- Export Excel Rekap mengabaikan kata kunci pencarian teks (`search`) dan hanya mengikuti filter periode, penjamin, dan akun bank.
- Pembayaran memperbarui `sudah_terbayar` pada invoice; update/hapus mengembalikan nilai lama dulu
  (decrease) agar konsisten.
- Buku besar disinkronkan idempoten (`deleteBySource` di dalam `syncFrom*`).
- Opsi pelanggan pada form create hanya yang punya faktur belum lunas dan belum berstatus proses `3`, sedangkan opsi filter pada Index dan Rekap memuat seluruh pelanggan agar data historis tetap dapat difilter.
- Lihat [Pendapatan — Invoice](pendapatan-invoice.md) dan [Konvensi Buku Besar & COA](fondasi/konvensi-bukubesar-coa.md).
