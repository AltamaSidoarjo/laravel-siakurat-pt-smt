<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsureModuleAccess;
use App\Models\BukuBesar;
use App\Models\Coa;
use App\Models\FakturPembelian;
use App\Models\FakturPenjualan;
use App\Models\Pelanggan;
use App\Models\PembayaranPembelian;
use App\Models\PenerimaanPenjualan;
use App\Models\SimrsImportPendapatan;
use App\Models\SimrsImportPendapatanJualObat;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class WebTableDateFormatTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutMiddleware(EnsureModuleAccess::class);
        $this->prepareTables();
    }

    public function test_invoice_pendapatan_datatable_formats_dates_and_supports_dd_mm_yyyy_search(): void
    {
        $pelanggan = Pelanggan::query()->forceCreate(['kode_pelanggan' => 'P01', 'nama_pelanggan' => 'Umum']);

        FakturPenjualan::query()->forceCreate([
            'pelanggan_id' => $pelanggan->id,
            'nomor_faktur' => 'FJ-001',
            'tanggal_faktur' => '2026-10-15',
            'grandtotal' => 500000,
            'sudah_terbayar' => 0,
            'updated_at' => '2026-10-16 09:45:00',
        ]);
        FakturPenjualan::query()->forceCreate([
            'pelanggan_id' => $pelanggan->id,
            'nomor_faktur' => 'FJ-002',
            'tanggal_faktur' => '2026-10-20',
            'grandtotal' => 750000,
            'sudah_terbayar' => 0,
            'updated_at' => '2026-10-21 11:30:00',
        ]);

        $response = $this->actingAs($this->makeUser())->getJson(route('pendapatan.invoice.load-data', [
            'startDate' => '2026-10-01',
            'endDate' => '2026-10-31',
            'search' => ['value' => '15-10-2026', 'regex' => 'false'],
            'columns' => [
                ['data' => 'nomor_faktur', 'name' => 'nomor_faktur', 'searchable' => 'true', 'orderable' => 'true'],
                ['data' => 'tanggal_faktur', 'name' => 'tanggal_faktur', 'searchable' => 'true', 'orderable' => 'true'],
            ],
        ]));

        $response->assertOk();
        $this->assertCount(1, $response->json('data'));
        $this->assertSame('15-10-2026', $response->json('data.0.tanggal_faktur'));
        $this->assertSame('16-10-2026 09:45', $response->json('data.0.updated_at'));
    }

    public function test_penerimaan_pendapatan_datatable_formats_date_and_supports_dd_mm_yyyy_search(): void
    {
        $bank = Coa::query()->forceCreate(['kode' => '1101', 'nama' => 'Kas Utama']);
        $pelanggan = Pelanggan::query()->forceCreate(['kode_pelanggan' => 'P01', 'nama_pelanggan' => 'Umum']);

        PenerimaanPenjualan::query()->forceCreate([
            'pelanggan_id' => $pelanggan->id,
            'akun_bank_id' => $bank->id,
            'nomer' => 'PP-001',
            'tanggal' => '2026-10-18',
            'jumlah_pembayaran' => 250000,
        ]);
        PenerimaanPenjualan::query()->forceCreate([
            'pelanggan_id' => $pelanggan->id,
            'akun_bank_id' => $bank->id,
            'nomer' => 'PP-002',
            'tanggal' => '2026-10-22',
            'jumlah_pembayaran' => 150000,
        ]);

        $response = $this->actingAs($this->makeUser())->getJson(route('pendapatan.penerimaan.load-data', [
            'startDate' => '2026-10-01',
            'endDate' => '2026-10-31',
            'search' => ['value' => '18-10-2026', 'regex' => 'false'],
            'columns' => [
                ['data' => 'nomer', 'name' => 'nomer', 'searchable' => 'true', 'orderable' => 'true'],
                ['data' => 'tanggal', 'name' => 'tanggal', 'searchable' => 'true', 'orderable' => 'true'],
            ],
        ]));

        $response->assertOk();
        $this->assertCount(1, $response->json('data'));
        $this->assertSame('18-10-2026', $response->json('data.0.tanggal'));
    }

    public function test_invoice_pembelian_datatable_formats_dates_while_csv_stays_iso(): void
    {
        $supplier = Supplier::query()->forceCreate(['kode_supplier' => 'S01', 'nama_supplier' => 'PT Farma']);

        FakturPembelian::query()->forceCreate([
            'supplier_id' => $supplier->id,
            'nomer_faktur' => 'FB-001',
            'tanggal_faktur' => '2026-10-05',
            'tanggal_jatuh_tempo' => '2026-11-04',
            'grandtotal' => 1000000,
            'sudah_terbayar' => 0,
            'is_bridging' => 1,
        ]);
        FakturPembelian::query()->forceCreate([
            'supplier_id' => $supplier->id,
            'nomer_faktur' => 'FB-002',
            'tanggal_faktur' => '2026-10-08',
            'tanggal_jatuh_tempo' => '2026-11-08',
            'grandtotal' => 500000,
            'sudah_terbayar' => 0,
            'is_bridging' => 1,
        ]);

        $response = $this->actingAs($this->makeUser())->getJson(route('pembelian.invoice.load-data', [
            'startDate' => '2026-10-01',
            'endDate' => '2026-10-31',
            'search' => ['value' => '05-10-2026', 'regex' => 'false'],
            'columns' => [
                ['data' => 'nomer_faktur', 'name' => 'nomer_faktur', 'searchable' => 'true', 'orderable' => 'true'],
                ['data' => 'tanggal_faktur', 'name' => 'tanggal_faktur', 'searchable' => 'true', 'orderable' => 'true'],
                ['data' => 'tanggal_jatuh_tempo', 'name' => 'tanggal_jatuh_tempo', 'searchable' => 'true', 'orderable' => 'true'],
            ],
        ]));

        $response->assertOk();
        $this->assertCount(1, $response->json('data'));
        $this->assertSame('05-10-2026', $response->json('data.0.tanggal_faktur'));
        $this->assertSame('04-11-2026', $response->json('data.0.tanggal_jatuh_tempo'));

        $csvRes = $this->actingAs($this->makeUser())->get(route('pembelian.invoice.export-csv', [
            'startDate' => '2026-10-01',
            'endDate' => '2026-10-31',
        ]));
        $csvRes->assertOk();
        $this->assertStringContainsString('2026-10-05', $csvRes->streamedContent());
        $this->assertStringContainsString('2026-11-04', $csvRes->streamedContent());
    }

    public function test_pembayaran_pembelian_datatable_formats_date_and_supports_dd_mm_yyyy_search(): void
    {
        $bank = Coa::query()->forceCreate(['kode' => '1101', 'nama' => 'Kas Utama']);
        $supplier = Supplier::query()->forceCreate(['kode_supplier' => 'S01', 'nama_supplier' => 'PT Farma']);

        PembayaranPembelian::query()->forceCreate([
            'supplier_id' => $supplier->id,
            'akun_bank_id' => $bank->id,
            'nomer_pembayaran' => 'BP-001',
            'tanggal' => '2026-10-19',
            'total_bayar' => 300000,
        ]);
        PembayaranPembelian::query()->forceCreate([
            'supplier_id' => $supplier->id,
            'akun_bank_id' => $bank->id,
            'nomer_pembayaran' => 'BP-002',
            'tanggal' => '2026-10-25',
            'total_bayar' => 450000,
        ]);

        $response = $this->actingAs($this->makeUser())->getJson(route('pembelian.pembayaran.load-data', [
            'startDate' => '2026-10-01',
            'endDate' => '2026-10-31',
            'search' => ['value' => '19-10-2026', 'regex' => 'false'],
            'columns' => [
                ['data' => 'nomer_pembayaran', 'name' => 'nomer_pembayaran', 'searchable' => 'true', 'orderable' => 'true'],
                ['data' => 'tanggal', 'name' => 'tanggal', 'searchable' => 'true', 'orderable' => 'true'],
            ],
        ]));

        $response->assertOk();
        $this->assertCount(1, $response->json('data'));
        $this->assertSame('19-10-2026', $response->json('data.0.tanggal'));
    }

    public function test_bridging_pembelian_datatable_formats_dates_and_supports_dd_mm_yyyy_search(): void
    {
        $supplier = Supplier::query()->forceCreate(['kode_supplier' => 'S01', 'nama_supplier' => 'PT Farma']);

        FakturPembelian::query()->forceCreate([
            'supplier_id' => $supplier->id,
            'nomer_faktur' => 'FB-001',
            'tanggal_faktur' => '2026-10-05',
            'tanggal_jatuh_tempo' => '2026-11-04',
            'grandtotal' => 1000000,
            'sudah_terbayar' => 0,
            'is_bridging' => 1,
        ]);

        $response = $this->actingAs($this->makeUser())->getJson(route('bridging.pembelian.load-imported-data', [
            'startDate' => '2026-10-01',
            'endDate' => '2026-10-31',
            'search' => ['value' => '05-10-2026', 'regex' => 'false'],
        ]));

        $response->assertOk();
        $this->assertCount(1, $response->json('data'));
        $this->assertSame('05-10-2026', $response->json('data.0.tanggal_faktur_display'));
        $this->assertSame('04-11-2026', $response->json('data.0.tanggal_jatuh_tempo_display'));
    }

    public function test_bridging_pendapatan_and_kunjungan_format_dates_as_dd_mm_yyyy(): void
    {
        SimrsImportPendapatan::query()->forceCreate([
            'nomer_billing' => 'BIL-001',
            'tanggal_reg' => '2026-10-12',
            'nama_pasien' => 'Andi',
            'dokter' => 'Dr. Budi',
            'poli' => 'Poli Umum',
            'status_layanan' => 'Ralan',
            'penjamin' => 'Umum',
            'total_tagihan' => 200000,
            'import_ke' => 'InvoicePendapatan',
        ]);

        $bridgingRes = $this->actingAs($this->makeUser())->getJson(route('bridging.pendapatan.load-imported-data', [
            'startDate' => '2026-10-01',
            'endDate' => '2026-10-31',
            'search' => ['value' => '12-10-2026', 'regex' => 'false'],
        ]));
        $bridgingRes->assertOk();
        $this->assertCount(1, $bridgingRes->json('data'));
        $this->assertSame('12-10-2026', $bridgingRes->json('data.0.tanggal_reg_display'));

        $kunjunganRes = $this->actingAs($this->makeUser())->getJson(route('laporan.pendapatan.kunjungan.load-data', [
            'startDate' => '2026-10-01',
            'endDate' => '2026-10-31',
            'search' => ['value' => '12-10-2026', 'regex' => 'false'],
        ]));
        $kunjunganRes->assertOk();
        $this->assertCount(1, $kunjunganRes->json('data'));
        $this->assertSame('12-10-2026', $kunjunganRes->json('data.0.tanggal_reg'));
    }

    public function test_bridging_obat_and_penjualan_obat_format_dates_as_dd_mm_yyyy(): void
    {
        SimrsImportPendapatanJualObat::query()->forceCreate([
            'nomer_transaksi' => 'OBT-001',
            'tanggal' => '2026-10-14',
            'nama_pelanggan' => 'Pasien Umum',
            'jenis_jual' => 'Jual Bebas',
            'grandtotal' => 75000,
        ]);

        $bridgingObat = $this->actingAs($this->makeUser())->getJson(route('bridging.pendapatan-obat.load-imported-data', [
            'startDate' => '2026-10-01',
            'endDate' => '2026-10-31',
            'search' => ['value' => '14-10-2026', 'regex' => 'false'],
        ]));
        $bridgingObat->assertOk();
        $this->assertCount(1, $bridgingObat->json('data'));
        $this->assertSame('14-10-2026', $bridgingObat->json('data.0.tanggal_display'));

        $penjualanObat = $this->actingAs($this->makeUser())->getJson(route('laporan.pendapatan.penjualan-obat.load-data', [
            'startDate' => '2026-10-01',
            'endDate' => '2026-10-31',
            'search' => ['value' => '14-10-2026', 'regex' => 'false'],
        ]));
        $penjualanObat->assertOk();
        $this->assertCount(1, $penjualanObat->json('data'));
        $this->assertSame('14-10-2026', $penjualanObat->json('data.0.tanggal'));
    }

    public function test_rincian_transaksi_bukubesar_formats_date_and_preserves_tanggal_raw(): void
    {
        $coa = Coa::query()->forceCreate(['kode' => '1101', 'nama' => 'Kas']);

        BukuBesar::query()->forceCreate([
            'coa_id' => $coa->id,
            'nomer' => 'JU-001',
            'tanggal' => '2026-10-09',
            'sumber_transaksi' => 'Jurnal Umum',
            'keterangan' => 'Setoran kas',
            'nominal' => 100000,
            'tipe_mutasi' => 'D',
        ]);
        BukuBesar::query()->forceCreate([
            'coa_id' => $coa->id,
            'nomer' => 'JU-002',
            'tanggal' => '2026-10-11',
            'sumber_transaksi' => 'Jurnal Umum',
            'keterangan' => 'Setoran lain',
            'nominal' => 200000,
            'tipe_mutasi' => 'D',
        ]);

        $response = $this->actingAs($this->makeUser())->getJson(route('laporan.keuangan.rincian-transaksi-bukubesar.load-data', [
            'startDate' => '2026-10-01',
            'endDate' => '2026-10-31',
            'search' => ['value' => '09-10-2026', 'regex' => 'false'],
            'columns' => [
                ['data' => 'nomer', 'name' => 'nomer', 'searchable' => 'true', 'orderable' => 'true'],
                ['data' => 'tanggal', 'name' => 'tanggal', 'searchable' => 'true', 'orderable' => 'true'],
            ],
        ]));

        $response->assertOk();
        $this->assertCount(1, $response->json('data'));
        $this->assertSame('09-10-2026', $response->json('data.0.tanggal'));
        $this->assertSame('2026-10-09', $response->json('data.0.tanggal_raw'));
    }

    private function makeUser(): User
    {
        return User::factory()->make([
            'name' => 'Tester',
            'email' => 'tester@example.com',
        ]);
    }

    private function prepareTables(): void
    {
        foreach ([
            'bukubesar',
            'simrs_import_pendapatan_jual_obat',
            'simrs_import_pendapatan',
            'pembayaran_pembelian',
            'faktur_pembelian',
            'penerimaan_penjualan',
            'faktur_penjualan',
            'pelanggan',
            'supplier',
            'coa',
        ] as $table) {
            Schema::dropIfExists($table);
        }

        Schema::create('coa', function (Blueprint $table) {
            $table->increments('id');
            $table->string('kode')->unique();
            $table->string('nama');
            $table->tinyInteger('status_aktif')->default(1);
            $table->boolean('is_postable')->default(true);
            $table->timestamps();
        });

        Schema::create('pelanggan', function (Blueprint $table) {
            $table->increments('id');
            $table->string('kode_pelanggan')->nullable();
            $table->string('nama_pelanggan');
            $table->boolean('status_aktif')->default(true);
            $table->timestamps();
        });

        Schema::create('supplier', function (Blueprint $table) {
            $table->increments('id');
            $table->string('kode_supplier')->nullable();
            $table->string('nama_supplier');
            $table->boolean('status_aktif')->default(true);
            $table->timestamps();
        });

        Schema::create('faktur_penjualan', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('pelanggan_id')->nullable();
            $table->string('nomor_faktur');
            $table->date('tanggal_faktur');
            $table->string('nama_dokter')->nullable();
            $table->string('nomer_rekam_medis')->nullable();
            $table->string('nama_pasien')->nullable();
            $table->string('nama_poli')->nullable();
            $table->string('nama_penjamin')->nullable();
            $table->decimal('grandtotal', 15, 2)->default(0);
            $table->decimal('sudah_terbayar', 15, 2)->default(0);
            $table->integer('status_proses')->default(0);
            $table->timestamps();
        });

        Schema::create('penerimaan_penjualan', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('pelanggan_id')->nullable();
            $table->unsignedInteger('akun_bank_id')->nullable();
            $table->unsignedInteger('akun_piutang_id')->nullable();
            $table->unsignedInteger('akun_selisih_tarif_id')->nullable();
            $table->string('nomer');
            $table->date('tanggal');
            $table->decimal('jumlah_pembayaran', 15, 2)->default(0);
            $table->decimal('selisih_tarif', 15, 2)->default(0);
            $table->text('keterangan')->nullable();
            $table->timestamps();
        });

        Schema::create('faktur_pembelian', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('supplier_id')->nullable();
            $table->string('nomer_faktur');
            $table->date('tanggal_faktur')->nullable();
            $table->date('tanggal_jatuh_tempo')->nullable();
            $table->string('kode_bangsal')->nullable();
            $table->string('kategori_faktur')->nullable();
            $table->decimal('grandtotal', 15, 2)->default(0);
            $table->decimal('sudah_terbayar', 15, 2)->default(0);
            $table->string('status_proses')->default('0');
            $table->tinyInteger('is_bridging')->default(0);
            $table->timestamps();
        });

        Schema::create('pembayaran_pembelian', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('supplier_id')->nullable();
            $table->unsignedInteger('akun_bank_id')->nullable();
            $table->unsignedInteger('akun_hutang_id')->nullable();
            $table->unsignedInteger('akun_potongan_admin_id')->nullable();
            $table->string('nomer_pembayaran');
            $table->date('tanggal');
            $table->decimal('total_bayar', 15, 2)->default(0);
            $table->decimal('potongan_admin', 15, 2)->default(0);
            $table->text('keterangan')->nullable();
            $table->timestamps();
        });

        Schema::create('simrs_import_pendapatan', function (Blueprint $table) {
            $table->increments('id');
            $table->string('nomer_billing');
            $table->date('tanggal_reg');
            $table->string('nama_pasien')->nullable();
            $table->string('dokter')->nullable();
            $table->string('poli')->nullable();
            $table->string('status_layanan')->nullable();
            $table->string('penjamin')->nullable();
            $table->decimal('total_tagihan', 15, 2)->default(0);
            $table->string('import_ke')->nullable();
            $table->timestamps();
        });

        Schema::create('simrs_import_pendapatan_jual_obat', function (Blueprint $table) {
            $table->increments('id');
            $table->string('nomer_transaksi');
            $table->date('tanggal');
            $table->string('nama_pelanggan')->nullable();
            $table->string('jenis_jual')->nullable();
            $table->string('kode_gudang')->nullable();
            $table->string('nama_rekening')->nullable();
            $table->text('keterangan')->nullable();
            $table->decimal('ongkir', 15, 2)->default(0);
            $table->decimal('ppn', 15, 2)->default(0);
            $table->decimal('grandtotal', 15, 2)->default(0);
            $table->timestamps();
        });

        Schema::create('bukubesar', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('coa_id');
            $table->string('nomer')->nullable();
            $table->unsignedInteger('sumber_id')->nullable();
            $table->date('tanggal');
            $table->string('sumber_transaksi')->nullable();
            $table->text('keterangan')->nullable();
            $table->decimal('nominal', 15, 2)->default(0);
            $table->string('tipe_mutasi', 2);
            $table->timestamps();
        });
    }
}
