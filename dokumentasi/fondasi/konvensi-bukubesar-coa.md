# Konvensi Buku Besar & COA

## Ringkasan

Inti akuntansi Siakurat terdiri dari **COA** (Chart of Accounts), **Jurnal Umum**, dan
**Buku Besar**. Setiap transaksi keuangan (jurnal umum, kasbank, penerimaan pendapatan,
pembayaran pembelian, hasil bridging) menghasilkan mutasi pada tabel `bukubesar` melalui
`BukuBesarService`.

Implementasi utama:

- `app/Models/Coa.php`, `app/Models/TipeCoa.php`
- `app/Models/JurnalUmum.php`, `app/Models/JurnalUmumRinci.php`
- `app/Models/BukuBesar.php`
- `app/Services/Bukubesar/BukuBesarService.php`

## COA (Chart of Accounts)

Tabel `coa`. Kolom penting:

| Kolom | Keterangan |
| --- | --- |
| `kode`, `nama` | Kode dan nama akun |
| `parent_coa` | Referensi ke COA induk (self relation) → struktur hirarki |
| `tipe_coa` | Klasifikasi tipe akun (lihat `TipeCoa`) |
| `status_aktif` | `1` aktif |
| `is_postable` | Boleh menerima posting transaksi |
| `arus_kas_aktivitas`, `arus_kas_kelompok` | Klasifikasi untuk laporan arus kas |

Relasi & scope (`app/Models/Coa.php`):

- `parent()` / `children()` — hirarki akun.
- `bukuBesar()` — mutasi buku besar milik akun.
- `scopeActive()` — `status_aktif = 1`.
- `scopeLeaf()` — akun tanpa anak (daun).
- `scopeActiveLeaf()` — aktif dan daun.
- `scopeSelectableTransaction()` — akun yang boleh dipilih pada transaksi (`activeLeaf()` urut `kode`).

> Konvensi: hanya **akun daun aktif** yang dipakai untuk input transaksi. Akun induk berfungsi
> sebagai pengelompokan/agregasi laporan.

### TipeCoa

Tabel `tipe_coa` (`nama`, `status_aktif`). Nilai `tipe_coa` dipakai untuk klasifikasi bisnis,
mis. akun bertipe `Kasbank` atau tipe yang mengandung teks `piutang` dipakai untuk menentukan
akun kas/piutang pada beberapa alur (lihat modul Bridging Pendapatan dan Penerimaan Pendapatan).

## Jurnal Umum

- `jurnal_umum` (header): `nomer`, `tanggal`, `keterangan`, `debit`, `kredit`.
- `jurnal_umum_rinci` (baris): `coa_id`, `debit`, `kredit`, `catatan`.
- Relasi: `JurnalUmum::rincian()` → `JurnalUmumRinci`.
- Scope: `JurnalUmum::scopeBetweenDates($start, $end)`.
- Nominal disimpan `decimal:2`.

Konvensi keseimbangan: total `debit` harus sama dengan total `kredit`. Alur pembuat jurnal
(mis. bridging cabang Jurnal Umum) menghentikan proses jika tidak balance.

## Buku Besar

Tabel `bukubesar` adalah **mutasi akun** yang diturunkan dari transaksi sumber.

| Kolom | Keterangan |
| --- | --- |
| `coa_id` | Akun terdampak |
| `sumber_transaksi` | Jenis transaksi sumber (mis. `Jurnal Umum`, `Kasbank Penerimaan`) |
| `sumber_id` | ID record sumber |
| `nomer` | Nomor dokumen sumber |
| `tanggal` | Tanggal mutasi |
| `periode_tahun`, `periode_bulan` | Periode diturunkan dari `tanggal` |
| `nominal` | Nilai mutasi (`decimal:2`) |
| `tipe_mutasi` | `D` (debit) atau `K` (kredit) |
| `keterangan` | Catatan |

Scope: `BukuBesar::scopeForSource($sumberTransaksi, $sumberId)`.

Index performa pada tabel `bukubesar`:
- `(coa_id, tanggal)` — percepatan query histori mutasi per akun
- `tanggal` — percepatan agregasi laporan keuangan berbasis tanggal
- `(sumber_transaksi, sumber_id)` — percepatan pembersihan mutasi via `deleteBySource()` dan delete massal bridging
- `nomer` — percepatan penelusuran mutasi berdasarkan nomor dokumen transaksi

### Pembacaan Buku Bank

`Kasbank\BukuBankService` membaca tabel `bukubesar` tanpa mengubah data. Akun yang dapat
dipilih dibatasi pada akun daun dengan `tipe_coa = Kasbank` secara case-insensitive. Akun
nonaktif tetap tersedia untuk penelusuran histori. Saldo awal dihitung dari debit dikurangi
kredit sebelum tanggal mulai, kemudian setiap mutasi periode memperbarui saldo berjalan.
Lihat [Kasbank — Buku Bank](../kasbank-buku-bank.md) untuk endpoint dan alur lengkap.

## Sinkronisasi via BukuBesarService

`BukuBesarService` bertanggung jawab mengisi ulang mutasi buku besar dari transaksi sumber.
Pola umum tiap method `syncFrom*`:

1. Hapus mutasi lama untuk sumber yang sama (`deleteBySource($sumberTransaksi, $sumberId)`).
2. Susun payload baris debit/kredit dari data transaksi.
3. Turunkan periode dari tanggal via `resolvePeriode($tanggal)`.
4. Insert massal ke tabel `bukubesar`.

Method yang tersedia dan nilai `sumber_transaksi` yang dihasilkan:

| Method | `sumber_transaksi` | Ringkas mutasi |
| --- | --- | --- |
| `syncFromJurnalUmum()` | `Jurnal Umum` | Per baris rincian: `D` bila debit>0, selain itu `K` |
| `syncFromKasbankPenerimaan()` | `Kasbank Penerimaan` | Akun kas `D` (total); tiap rincian `K` |
| `syncFromKasbankPembayaran()` | `Kasbank Pembayaran` | Akun kas `K` (total); tiap rincian `D` |
| `syncFromPenerimaanPendapatan()` | `Penerimaan Pendapatan` | Bank `D`; Piutang `K`; Selisih tarif `K/D` bila ada |
| `syncFromPembayaranPembelian()` | `Pembayaran Pembelian` | Hutang `D`; Bank `K` (total−potongan); Potongan admin `K` bila ada |
| `deleteBySource()` | — | Hapus semua mutasi untuk sumber tertentu |
| `resolvePeriode()` (static) | — | Turunkan `periode_tahun`/`periode_bulan` dari tanggal |

### Aturan Debit/Kredit per Sumber (detail)

- **Jurnal Umum**: baris dengan `debit > 0` → `tipe_mutasi = D` dengan `nominal = debit`;
  selain itu `tipe_mutasi = K` dengan `nominal = kredit`. Baris tanpa `coa_id` diabaikan.
- **Kasbank Penerimaan**: satu baris akun kas `D` sebesar total; tiap rincian akun lawan `K`.
- **Kasbank Pembayaran**: satu baris akun kas `K` sebesar total; tiap rincian akun lawan `D`.
- **Penerimaan Pendapatan**: Bank `D = jumlah_pembayaran`; Piutang `K = jumlah_pembayaran − selisih_tarif`;
  bila ada selisih tarif, akun selisih tarif `K` (selisih>0) atau `D` (selisih<0) sebesar `abs(selisih)`.
- **Pembayaran Pembelian**: Hutang `D = total_bayar`; Bank `K = total_bayar − potongan_admin`;
  bila ada potongan admin, akun potongan `K` sebesar `potongan_admin`.
- **Invoice Pendapatan hasil bridging obat/BHP**: rincian jurnal SIMRS dipetakan ke COA dan dicatat
  dengan `sumber_transaksi = 'Invoice Pendapatan'`, `sumber_id = faktur_penjualan.id`, dan nomor
  faktur sebagai `nomer`. Akun lawan terpilih memakai `MappingLawanPendapatanSimrs`; rincian lain
  memakai `MappingCoaSimrs`, sehingga baris HPP/persediaan tetap tercatat pada COA umumnya.
  Penghapusan invoice oleh bridging menghapus mutasi berdasarkan ketiga identitas tersebut.
- **Invoice Piutang Obat & BHP hasil bridging**: jurnal `PIUTANG DI APOTEK` terbaru disalin per
  baris. Rekening SIMRS `117000` menggunakan `MappingLawanPendapatanSimrs` sebagai akun piutang,
  walaupun tipe COA lokalnya dapat berupa `Aktiva Lancar lainnya`; rekening jurnal lainnya memakai
  `MappingCoaSimrs`. Mutasi menggunakan `sumber_transaksi = 'Invoice Piutang Obat'` dan
  `sumber_id = faktur_penjualan.id`; nomor invoice dan mutasi memakai prefix `P-` pada nomor piutang
  SIMRS untuk mencegah benturan nomor billing, dan penghapusan hanya membersihkan mutasi dengan
  sumber dan invoice tersebut.

### Diagram Sinkronisasi

```mermaid
flowchart TD
    A["Transaksi sumber disimpan/diubah"] --> B["BukuBesarService::syncFrom*()"]
    B --> C["deleteBySource(sumber, id) hapus mutasi lama"]
    C --> D["Susun payload baris D/K"]
    D --> E["resolvePeriode(tanggal)"]
    E --> F["BukuBesar::insert(payload)"]
    G["Transaksi sumber dihapus"] --> H["deleteBySource(sumber, id)"]
```

## Integritas Referensi & Penghapusan COA

Penghapusan akun pada `CoaService::delete()` dilindungi oleh `CoaService::canDelete()` melalui tiga lapis pemeriksaan:

1. **Hirarki (`hasChildren()`)** — menolak penghapusan jika akun masih memiliki sub-akun turunan.
2. **Riwayat Transaksi (`hasTransactions()`)** — menolak jika akun sudah dipakai di `bukubesar`, `jurnal_umum_rinci`, `kasbank_penerimaan*`, `kasbank_pembayaran*`, `faktur_penjualan`, `penerimaan_penjualan`, atau `pembayaran_pembelian`.
3. **Konfigurasi Sistem (`isReferencedInConfigurations()`)** — menolak jika akun masih terikat di tabel konfigurasi, mapping, atau preferensi.

### Aturan Penambahan Modul / Tabel Baru yang Mereferensikan COA

Setiap kali modul, submodul, atau migrasi baru menambahkan kolom/FK yang menunjuk ke `coa.id` (`coa_id`, `akun_*_id`, `*_coa_id`), pengembang **wajib** menentukan apakah tabel tersebut masuk ke `CoaService` berdasarkan klasifikasinya:

| Klasifikasi Tabel | Target di `CoaService` | Risiko Jika Terlewat (berdasarkan `DELETE_RULE` FK) |
| --- | --- | --- |
| Transaksi / mutasi keuangan | `hasTransactions()` | FK `RESTRICT`: HTTP 500 `SQLSTATE[23000]` / `1451` saat hapus COA; merusak integritas historis |
| Konfigurasi / mapping / setting / preferensi | `isReferencedInConfigurations()` via `configurationReferences()` | FK `RESTRICT`: HTTP 500 saat hapus COA. FK `CASCADE` / `SET NULL`: **konfigurasi terhapus/berubah menjadi `NULL` secara diam-diam** (*silent data loss*) |
| Log historis murni / snapshot tanpa FK aktif | Tidak perlu didaftarkan *(opsional, catat alasannya)* | — |

Konvensi implementasi:

- Gunakan nama tabel langsung dari Model Eloquent (`(new Model())->getTable()`) bila model tersedia, dan verifikasi nama kolom aktual pada skema/migrasi (mis. `mapping_pendapatan_kamar.pendapatan_kamar_coa_id`).
- Jangan menutupi potensi salah tulis kolom menggunakan `Schema::hasColumn()`; biarkan gagal cepat (*fail-fast*) saat pengujian.
- Tambahkan test kasus penghapusan COA di `tests/Feature/CoaDeletionIntegrityTest.php` dan perbarui daftar tabel di [`dokumentasi/bukubesar-coa.md`](../bukubesar-coa.md).

## Catatan Penting

- Sinkronisasi bersifat **idempoten** karena selalu menghapus mutasi lama untuk sumber yang sama
  sebelum menyisipkan yang baru. Aman dipanggil ulang saat update.
- Saat menghapus transaksi sumber, panggil `deleteBySource(...)` agar buku besar tetap konsisten.
- `resolvePeriode()` mengembalikan `null` untuk tanggal kosong/tak valid, sehingga periode bisa
  kosong bila tanggal tidak tersedia.
- Untuk deteksi jurnal tidak balance, lihat modul [Laporan Keuangan](../laporan-keuangan.md) dan
  [Bridging Pendapatan](../bridging-pendapatan.md).
