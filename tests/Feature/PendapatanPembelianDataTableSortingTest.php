<?php

namespace Tests\Feature;

use App\Models\Coa;
use App\Models\FakturPembelian;
use App\Models\FakturPenjualan;
use App\Models\Pelanggan;
use App\Models\PembayaranPembelian;
use App\Models\PenerimaanPenjualan;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class PendapatanPembelianDataTableSortingTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->prepareTables();
    }

    public function test_invoice_pendapatan_load_data_supports_sorting_on_all_columns(): void
    {
        FakturPenjualan::query()->forceCreate([
            'nomor_faktur' => 'INV-P-001',
            'tanggal_faktur' => '2026-10-10',
            'nama_dokter' => 'Dr. Zeta',
            'nomer_rekam_medis' => 'RM-02',
            'nama_pasien' => 'Budi',
            'nama_poli' => 'Poli Umum',
            'nama_penjamin' => 'Umum',
            'grandtotal' => 500000,
            'sudah_terbayar' => 500000,
            'updated_at' => '2026-10-11 08:15:00',
        ]);

        FakturPenjualan::query()->forceCreate([
            'nomor_faktur' => 'INV-P-002',
            'tanggal_faktur' => '2026-10-05',
            'nama_dokter' => 'Dr. Alpha',
            'nomer_rekam_medis' => 'RM-01',
            'nama_pasien' => 'Andi',
            'nama_poli' => 'Poli Anak',
            'nama_penjamin' => 'BPJS',
            'grandtotal' => 1200000,
            'sudah_terbayar' => 200000,
            'updated_at' => '2026-10-12 14:30:00',
        ]);

        $columns = [
            0 => ['data' => 'nomor_faktur', 'name' => 'nomor_faktur'],
            1 => ['data' => 'tanggal_faktur', 'name' => 'tanggal_faktur'],
            2 => ['data' => 'nama_dokter', 'name' => 'nama_dokter'],
            7 => ['data' => 'nominal', 'name' => 'grandtotal'],
            9 => ['data' => 'kurang_bayar', 'name' => 'kurang_bayar'],
            10 => ['data' => 'status_text', 'name' => 'status_proses'],
            11 => ['data' => 'updated_at', 'name' => 'updated_at'],
        ];

        $user = $this->makeUser();

        $resTanggalAsc = $this->actingAs($user)->getJson(route('pendapatan.invoice.load-data', [
            'startDate' => '2026-10-01',
            'endDate' => '2026-10-31',
            'columns' => $columns,
            'order' => [['column' => 1, 'dir' => 'asc']],
        ]));
        $resTanggalAsc->assertOk();
        $this->assertSame(['INV-P-002', 'INV-P-001'], array_column($resTanggalAsc->json('data'), 'nomor_faktur'));

        $resKurangBayarDesc = $this->actingAs($user)->getJson(route('pendapatan.invoice.load-data', [
            'startDate' => '2026-10-01',
            'endDate' => '2026-10-31',
            'columns' => $columns,
            'order' => [['column' => 9, 'dir' => 'desc']],
        ]));
        $resKurangBayarDesc->assertOk();
        $this->assertSame(['INV-P-002', 'INV-P-001'], array_column($resKurangBayarDesc->json('data'), 'nomor_faktur'));

        $resStatusDesc = $this->actingAs($user)->getJson(route('pendapatan.invoice.load-data', [
            'startDate' => '2026-10-01',
            'endDate' => '2026-10-31',
            'columns' => $columns,
            'order' => [['column' => 10, 'dir' => 'desc']],
        ]));
        $resStatusDesc->assertOk();
        $this->assertSame(['INV-P-001', 'INV-P-002'], array_column($resStatusDesc->json('data'), 'nomor_faktur'));

        $resUpdatedAtDesc = $this->actingAs($user)->getJson(route('pendapatan.invoice.load-data', [
            'startDate' => '2026-10-01',
            'endDate' => '2026-10-31',
            'columns' => $columns,
            'order' => [['column' => 11, 'dir' => 'desc']],
        ]));
        $resUpdatedAtDesc->assertOk();
        $this->assertSame(['INV-P-002', 'INV-P-001'], array_column($resUpdatedAtDesc->json('data'), 'nomor_faktur'));
        $this->assertSame(['2026-10-12 14:30', '2026-10-11 08:15'], array_column($resUpdatedAtDesc->json('data'), 'updated_at'));
    }

    public function test_invoice_pendapatan_export_csv_includes_updated_at_column(): void
    {
        FakturPenjualan::query()->forceCreate([
            'nomor_faktur' => 'INV-P-001',
            'tanggal_faktur' => '2026-10-10',
            'nama_dokter' => 'Dr. Zeta',
            'nomer_rekam_medis' => 'RM-02',
            'nama_pasien' => 'Budi',
            'nama_poli' => 'Poli Umum',
            'nama_penjamin' => 'Umum',
            'grandtotal' => 500000,
            'sudah_terbayar' => 500000,
            'updated_at' => '2026-10-11 08:15:00',
        ]);

        $response = $this->actingAs($this->makeUser())->get(route('pendapatan.invoice.export-csv', [
            'startDate' => '2026-10-01',
            'endDate' => '2026-10-31',
        ]));

        $response->assertOk();
        $content = $response->streamedContent();
        $this->assertStringContainsString('Terakhir Diubah', $content);
        $this->assertStringContainsString('2026-10-11 08:15', $content);
    }

    public function test_penerimaan_pendapatan_load_data_supports_sorting_and_preserves_id_links(): void
    {
        $pelangganA = Pelanggan::query()->create(['kode_pelanggan' => 'P02', 'nama_pelanggan' => 'Alpha Care', 'status_aktif' => true]);
        $pelangganB = Pelanggan::query()->create(['kode_pelanggan' => 'P01', 'nama_pelanggan' => 'Zeta Care', 'status_aktif' => true]);
        $bankA = Coa::query()->create(['kode' => '1102', 'nama' => 'Bank Alpha', 'status_aktif' => 1, 'is_postable' => true]);
        $bankB = Coa::query()->create(['kode' => '1101', 'nama' => 'Bank Zeta', 'status_aktif' => 1, 'is_postable' => true]);

        $first = PenerimaanPenjualan::query()->create([
            'pelanggan_id' => $pelangganB->id,
            'akun_bank_id' => $bankB->id,
            'akun_piutang_id' => $bankB->id,
            'nomer' => 'PP-001',
            'tanggal' => '2026-10-12',
            'jumlah_pembayaran' => 300000,
            'keterangan' => 'Zebra ket',
        ]);

        $second = PenerimaanPenjualan::query()->create([
            'pelanggan_id' => $pelangganA->id,
            'akun_bank_id' => $bankA->id,
            'akun_piutang_id' => $bankA->id,
            'nomer' => 'PP-002',
            'tanggal' => '2026-10-03',
            'jumlah_pembayaran' => 900000,
            'keterangan' => 'Alpha ket',
        ]);

        $columns = [
            0 => ['data' => 'nomer', 'name' => 'nomer'],
            1 => ['data' => 'tanggal', 'name' => 'tanggal'],
            2 => ['data' => 'pelanggan_display', 'name' => 'pelanggan.nama_pelanggan'],
            3 => ['data' => 'akun_bank_display', 'name' => 'akunBank.nama'],
            4 => ['data' => 'jumlah_pembayaran_display', 'name' => 'jumlah_pembayaran'],
            5 => ['data' => 'keterangan', 'name' => 'keterangan'],
        ];

        $user = $this->makeUser();

        $resPelangganAsc = $this->actingAs($user)->getJson(route('pendapatan.penerimaan.load-data', [
            'startDate' => '2026-10-01',
            'endDate' => '2026-10-31',
            'columns' => $columns,
            'order' => [['column' => 2, 'dir' => 'asc']],
        ]));
        $resPelangganAsc->assertOk();
        $this->assertSame(['PP-002', 'PP-001'], array_column($resPelangganAsc->json('data'), 'nomer'));
        $this->assertStringContainsString("penerimaan/{$second->id}/edit", $resPelangganAsc->json('data.0.nomer_link'));
        $this->assertStringContainsString("penerimaan/{$first->id}/edit", $resPelangganAsc->json('data.1.nomer_link'));

        $resKeteranganAsc = $this->actingAs($user)->getJson(route('pendapatan.penerimaan.load-data', [
            'startDate' => '2026-10-01',
            'endDate' => '2026-10-31',
            'columns' => $columns,
            'order' => [['column' => 5, 'dir' => 'asc']],
        ]));
        $resKeteranganAsc->assertOk();
        $this->assertSame(['PP-002', 'PP-001'], array_column($resKeteranganAsc->json('data'), 'nomer'));
    }

    public function test_invoice_pembelian_load_data_supports_sorting_and_preserves_id_links(): void
    {
        $supplierA = Supplier::query()->create(['kode_supplier' => 'S01', 'nama_supplier' => 'Alpha Medika', 'status_aktif' => true]);
        $supplierB = Supplier::query()->create(['kode_supplier' => 'S02', 'nama_supplier' => 'Zeta Farma', 'status_aktif' => true]);

        $first = FakturPembelian::query()->create([
            'supplier_id' => $supplierB->id,
            'nomer_faktur' => 'FPB-001',
            'tanggal_faktur' => '2026-10-15',
            'tanggal_jatuh_tempo' => '2026-10-30',
            'grandtotal' => 500000,
            'sudah_terbayar' => 500000,
        ]);

        $second = FakturPembelian::query()->create([
            'supplier_id' => $supplierA->id,
            'nomer_faktur' => 'FPB-002',
            'tanggal_faktur' => '2026-10-05',
            'tanggal_jatuh_tempo' => '2026-10-20',
            'grandtotal' => 1500000,
            'sudah_terbayar' => 0,
        ]);

        $columns = [
            0 => ['data' => 'nomer_faktur', 'name' => 'nomer_faktur'],
            1 => ['data' => 'tanggal_faktur', 'name' => 'tanggal_faktur'],
            2 => ['data' => 'tanggal_jatuh_tempo', 'name' => 'tanggal_jatuh_tempo'],
            3 => ['data' => 'nama_supplier', 'name' => 'supplier.nama_supplier'],
            4 => ['data' => 'grandtotal_display', 'name' => 'grandtotal'],
            5 => ['data' => 'sudah_terbayar_display', 'name' => 'sudah_terbayar'],
            6 => ['data' => 'status_text', 'name' => 'status_proses'],
        ];

        $user = $this->makeUser();

        $resSupplierAsc = $this->actingAs($user)->getJson(route('pembelian.invoice.load-data', [
            'startDate' => '2026-10-01',
            'endDate' => '2026-10-31',
            'columns' => $columns,
            'order' => [['column' => 3, 'dir' => 'asc']],
        ]));
        $resSupplierAsc->assertOk();
        $this->assertSame(['FPB-002', 'FPB-001'], array_column($resSupplierAsc->json('data'), 'nomer_faktur'));
        $this->assertStringContainsString("invoice/{$second->id}", $resSupplierAsc->json('data.0.nomer_link'));
        $this->assertStringContainsString("invoice/{$first->id}", $resSupplierAsc->json('data.1.nomer_link'));

        $resStatusDesc = $this->actingAs($user)->getJson(route('pembelian.invoice.load-data', [
            'startDate' => '2026-10-01',
            'endDate' => '2026-10-31',
            'columns' => $columns,
            'order' => [['column' => 6, 'dir' => 'desc']],
        ]));
        $resStatusDesc->assertOk();
        $this->assertSame(['FPB-001', 'FPB-002'], array_column($resStatusDesc->json('data'), 'nomer_faktur'));
    }

    public function test_pembayaran_pembelian_load_data_supports_sorting_and_preserves_id_links(): void
    {
        $supplierA = Supplier::query()->create(['kode_supplier' => 'S01', 'nama_supplier' => 'Alpha Medika', 'status_aktif' => true]);
        $supplierB = Supplier::query()->create(['kode_supplier' => 'S02', 'nama_supplier' => 'Zeta Farma', 'status_aktif' => true]);
        $bankA = Coa::query()->create(['kode' => '1102', 'nama' => 'Bank Alpha', 'status_aktif' => 1, 'is_postable' => true]);
        $bankB = Coa::query()->create(['kode' => '1101', 'nama' => 'Bank Zeta', 'status_aktif' => 1, 'is_postable' => true]);

        $first = PembayaranPembelian::query()->create([
            'supplier_id' => $supplierB->id,
            'akun_bank_id' => $bankB->id,
            'akun_hutang_id' => $bankB->id,
            'nomer_pembayaran' => 'PPB-001',
            'tanggal' => '2026-10-14',
            'total_bayar' => 400000,
            'potongan_admin' => 10000,
            'keterangan' => 'Zebra bayar',
        ]);

        $second = PembayaranPembelian::query()->create([
            'supplier_id' => $supplierA->id,
            'akun_bank_id' => $bankA->id,
            'akun_hutang_id' => $bankA->id,
            'nomer_pembayaran' => 'PPB-002',
            'tanggal' => '2026-10-04',
            'total_bayar' => 1200000,
            'potongan_admin' => 2500,
            'keterangan' => 'Alpha bayar',
        ]);

        $columns = [
            0 => ['data' => 'nomer_pembayaran', 'name' => 'nomer_pembayaran'],
            1 => ['data' => 'tanggal', 'name' => 'tanggal'],
            2 => ['data' => 'supplier_display', 'name' => 'supplier.nama_supplier'],
            3 => ['data' => 'akun_bank_display', 'name' => 'akunBank.nama'],
            4 => ['data' => 'total_bayar_display', 'name' => 'total_bayar'],
            5 => ['data' => 'potongan_admin_display', 'name' => 'potongan_admin'],
            6 => ['data' => 'keterangan', 'name' => 'keterangan'],
        ];

        $user = $this->makeUser();

        $resSupplierAsc = $this->actingAs($user)->getJson(route('pembelian.pembayaran.load-data', [
            'startDate' => '2026-10-01',
            'endDate' => '2026-10-31',
            'columns' => $columns,
            'order' => [['column' => 2, 'dir' => 'asc']],
        ]));
        $resSupplierAsc->assertOk();
        $this->assertSame(['PPB-002', 'PPB-001'], array_column($resSupplierAsc->json('data'), 'nomer_pembayaran'));
        $this->assertStringContainsString("pembayaran/{$second->id}/edit", $resSupplierAsc->json('data.0.nomer_link'));
        $this->assertStringContainsString("pembayaran/{$first->id}/edit", $resSupplierAsc->json('data.1.nomer_link'));
        $this->assertStringContainsString("pembayaran/{$second->id}/print", $resSupplierAsc->json('data.0.print_link'));

        $resPotonganDesc = $this->actingAs($user)->getJson(route('pembelian.pembayaran.load-data', [
            'startDate' => '2026-10-01',
            'endDate' => '2026-10-31',
            'columns' => $columns,
            'order' => [['column' => 5, 'dir' => 'desc']],
        ]));
        $resPotonganDesc->assertOk();
        $this->assertSame(['PPB-001', 'PPB-002'], array_column($resPotonganDesc->json('data'), 'nomer_pembayaran'));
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
        foreach (['pembayaran_pembelian', 'faktur_pembelian', 'penerimaan_penjualan', 'faktur_penjualan', 'pelanggan', 'supplier', 'coa'] as $table) {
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
            $table->string('created_by')->nullable();
            $table->string('updated_by')->nullable();
            $table->timestamps();
        });

        Schema::create('faktur_pembelian', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('supplier_id')->nullable();
            $table->string('nomer_faktur');
            $table->date('tanggal_faktur')->nullable();
            $table->date('tanggal_jatuh_tempo')->nullable();
            $table->decimal('grandtotal', 15, 2)->default(0);
            $table->decimal('sudah_terbayar', 15, 2)->default(0);
            $table->string('status_proses')->default('0');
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
            $table->string('created_by')->nullable();
            $table->string('updated_by')->nullable();
            $table->timestamps();
        });
    }
}
