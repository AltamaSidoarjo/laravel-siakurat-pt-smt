<?php

namespace Tests\Unit;

use App\Models\Coa;
use App\Models\FakturPenjualan;
use App\Models\MappingPenjaminPiutang;
use App\Models\Pelaksana;
use App\Services\Bridging\BillingPendapatanApiService;
use App\Services\Bridging\BillingPendapatanInvoiceImportService;
use App\Services\Bridging\BridgingPendapatanService;
use App\Services\Bukubesar\BukuBesarService;
use App\Services\LogAktifitasService;
use App\Services\Pendapatan\InvoicePendapatanService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Mockery;
use Tests\TestCase;

class BillingPendapatanInvoiceImportServiceTest extends TestCase
{
    private BillingPendapatanApiService $candidateService;

    private LogAktifitasService $logService;

    private BillingPendapatanInvoiceImportService $service;

    private InvoicePendapatanService $invoiceService;

    protected function setUp(): void
    {
        parent::setUp();

        $this->prepareTables();

        $this->candidateService = Mockery::mock(BillingPendapatanApiService::class);
        $this->logService = Mockery::mock(LogAktifitasService::class);
        $this->candidateService
            ->shouldReceive('getPenjaminOptions')
            ->andReturn(collect([
                ['id' => '1', 'nama' => 'Umum'],
                ['id' => '2', 'nama' => 'BPJS'],
                ['id' => '3', 'nama' => 'Asuransi ABC'],
                ['id' => '4', 'nama' => 'Inhealth Indemity'],
            ]))
            ->byDefault();
        $this->invoiceService = new InvoicePendapatanService(new BukuBesarService, $this->logService);
        $this->service = new BillingPendapatanInvoiceImportService(
            $this->candidateService,
            $this->logService,
            $this->invoiceService,
        );
    }

    public function test_import_maps_pxrs_to_receivable_coa_and_creates_balanced_invoice_ledgers(): void
    {
        $umum = $this->createCoa('103000021', 'Piutang Pasien Umum', 'Piutang Usaha');
        $bpjs = $this->createCoa('103000024', 'Piutang Pasien BPJS Kesehatan', 'Piutang Usaha');
        $asuransi = $this->createCoa('103000022', 'Piutang Asuransi (Non BPJS Kesehatan)', 'Piutang Usaha');
        $pendapatan = $this->createCoa('440410001', 'Pendapatan Poli', 'Pendapatan');
        $this->createDefaultMappings($umum, $bpjs, $asuransi);

        $candidates = [
            $this->candidate('1001', '1001', ' u/PX ', 'Pasien Umum'),
            $this->candidate('1002', '1002', 'bpjs', 'Pasien BPJS'),
            $this->candidate('1003', '1003', 'Asuransi ABC', 'Pasien Asuransi'),
            $this->candidate('1004', '1004', '', 'Pasien Tanpa Penjamin'),
        ];

        $this->expectCandidates($candidates);
        foreach ($candidates as $candidate) {
            $this->candidateService->shouldReceive('getTagihanKunjungan')
                ->once()
                ->with($candidate['external_id'])
                ->andReturn($this->tagihanPayload($candidate['external_id'], [[
                    'nama' => 'Pelayanan',
                    'qty' => 2.0,
                    'harga' => 100_000.0,
                    'jumlah' => 200_000.0,
                    'dokterId' => null,
                    'dokterNama' => null,
                    'kelompokTagihanId' => '0207',
                    'kelompokTagihanNama' => 'Pemeriksaan',
                    'akunNomor' => '440410001',
                    'akunNama' => 'Pendapatan Poli',
                ]]));
        }
        $this->logService->shouldReceive('log')->times(4);

        $results = $this->import(array_column($candidates, 'external_id'));

        $this->assertTrue(collect($results)->every(fn (array $row) => $row['berhasil']));
        $this->assertDatabaseHas('faktur_penjualan', [
            'nomor_faktur' => '1001',
            'nomer_rawat' => '1001',
            'akun_piutang_id' => $umum->id,
            'kode_penjamin' => '1',
            'nama_penjamin' => 'Umum',
            'tanggal_faktur' => '2026-08-15 00:00:00',
            'grandtotal' => 200_000,
            'sudah_terbayar' => 0,
            'status_proses' => 0,
        ]);
        $this->assertDatabaseHas('faktur_penjualan', [
            'nomor_faktur' => '1002',
            'akun_piutang_id' => $bpjs->id,
        ]);
        $this->assertDatabaseHas('faktur_penjualan', [
            'nomor_faktur' => '1003',
            'akun_piutang_id' => $asuransi->id,
        ]);
        $this->assertDatabaseHas('faktur_penjualan', [
            'nomor_faktur' => '1004',
            'akun_piutang_id' => $umum->id,
            'kode_penjamin' => '1',
            'nama_penjamin' => 'Umum',
        ]);
        $this->assertDatabaseHas('pelanggan', [
            'kode_pelanggan' => '1',
            'nama_pelanggan' => 'Umum',
        ]);
        $this->assertSame(3, DB::table('pelanggan')->count());
        $this->assertSame(
            DB::table('faktur_penjualan')->where('nomor_faktur', '1001')->value('pelanggan_id'),
            DB::table('faktur_penjualan')->where('nomor_faktur', '1004')->value('pelanggan_id'),
        );

        $invoiceId = (int) DB::table('faktur_penjualan')
            ->where('nomor_faktur', '1002')
            ->value('id');
        $this->assertDatabaseHas('faktur_penjualan_rinci', [
            'faktur_penjualan_id' => $invoiceId,
            'harga' => 100_000,
            'kuantitas' => 2,
            'subtotal' => 200_000,
            'catatan' => 'Pelayanan',
            'coa_id' => $pendapatan->id,
        ]);
        $invoiceKeterangan = (string) DB::table('faktur_penjualan')
            ->where('id', $invoiceId)
            ->value('keterangan');
        $this->assertNotEmpty($invoiceKeterangan);
        $this->assertDatabaseHas('bukubesar', [
            'coa_id' => $bpjs->id,
            'sumber_id' => $invoiceId,
            'sumber_transaksi' => 'Invoice Pendapatan',
            'tanggal' => '2026-08-15',
            'tipe_mutasi' => 'D',
            'nominal' => 200_000,
            'keterangan' => $invoiceKeterangan,
        ]);
        $this->assertDatabaseHas('bukubesar', [
            'coa_id' => $pendapatan->id,
            'sumber_id' => $invoiceId,
            'sumber_transaksi' => 'Invoice Pendapatan',
            'tipe_mutasi' => 'K',
            'nominal' => 200_000,
            'keterangan' => $invoiceKeterangan,
        ]);
        $this->assertSame(
            DB::table('bukubesar')->where('sumber_id', $invoiceId)->where('tipe_mutasi', 'D')->sum('nominal'),
            DB::table('bukubesar')->where('sumber_id', $invoiceId)->where('tipe_mutasi', 'K')->sum('nominal'),
        );
        $this->assertDatabaseHas('simrs_import_pendapatan', ['nomer_billing' => '1002']);
    }

    public function test_same_guarantor_uses_service_specific_receivable_mapping_including_igd(): void
    {
        $rawatJalan = $this->createCoa('103000024-RJ', 'Piutang BPJS Rawat Jalan', 'Piutang Usaha');
        $rawatInap = $this->createCoa('103000024-RI', 'Piutang BPJS Rawat Inap', 'Piutang Usaha');
        $igd = $this->createCoa('103000024-IGD', 'Piutang BPJS IGD', 'Piutang Usaha');
        $this->createCoa('440410001', 'Pendapatan Poli', 'Pendapatan');
        $this->createMappingForLayanan('2', 'BPJS', $rawatJalan, 'rawat_jalan');
        $this->createMappingForLayanan('2', 'BPJS', $rawatInap, 'rawat_inap');
        $this->createMappingForLayanan('2', 'BPJS', $igd, 'igd');

        $candidates = [
            $this->candidate('ext-rj', 'RJ-001'),
            [...$this->candidate('ext-ri', 'RI-001'), 'status_lanjut' => 'Rawat Inap'],
            [...$this->candidate('ext-igd', 'IGD-001'), 'status_lanjut' => 'IGD'],
        ];
        $this->expectCandidates($candidates);
        foreach ($candidates as $candidate) {
            $this->expectRevenueDetails($candidate['external_id']);
        }
        $this->logService->shouldReceive('log')->times(3);

        $results = $this->import(array_column($candidates, 'external_id'));

        $this->assertTrue(collect($results)->every(fn (array $result) => $result['berhasil']));
        $this->assertDatabaseHas('faktur_penjualan', ['nomor_faktur' => 'RJ-001', 'akun_piutang_id' => $rawatJalan->id]);
        $this->assertDatabaseHas('faktur_penjualan', ['nomor_faktur' => 'RI-001', 'akun_piutang_id' => $rawatInap->id]);
        $this->assertDatabaseHas('faktur_penjualan', ['nomor_faktur' => 'IGD-001', 'akun_piutang_id' => $igd->id]);
    }

    public function test_missing_service_specific_mapping_reports_penjamin_and_service(): void
    {
        $this->createCoa('440410001', 'Pendapatan Poli', 'Pendapatan');
        $candidate = [...$this->candidate('ext-igd', 'IGD-001'), 'status_lanjut' => 'IGD'];
        $this->expectCandidates([$candidate]);
        $this->candidateService->shouldNotReceive('getTagihanKunjungan');
        $this->logService->shouldNotReceive('log');

        $result = $this->import(['ext-igd']);

        $this->assertFalse($result[0]['berhasil']);
        $this->assertSame(
            'Mapping akun piutang untuk penjamin BPJS layanan IGD belum disetting.',
            $result[0]['alasan_gagal'],
        );
        $this->assertNoImportWrites();
    }

    public function test_invoice_uses_guarantor_as_customer_and_keeps_patient_on_invoice(): void
    {
        $this->createRequiredCoas();
        $candidate = $this->candidate('ext-1', 'RJ-001', 'Inhealth Indemity', 'Nama Pasien');
        $candidate['nik'] = '3512345678901234';

        $this->expectCandidates([$candidate]);
        $this->expectRevenueDetails('ext-1');
        $this->logService->shouldReceive('log')->once();

        $result = $this->import(['ext-1']);

        $this->assertTrue($result[0]['berhasil']);
        $this->assertDatabaseHas('pelanggan', [
            'kode_pelanggan' => '4',
            'nama_pelanggan' => 'Inhealth Indemity',
        ]);
        $this->assertDatabaseMissing('pelanggan', ['kode_pelanggan' => 'RJ-001']);
        $this->assertDatabaseMissing('pelanggan', ['kode_pelanggan' => '3512345678901234']);
        $this->assertDatabaseHas('faktur_penjualan', [
            'nomor_faktur' => 'RJ-001',
            'nama_pasien' => 'Nama Pasien',
            'nomer_rekam_medis' => 'RM-001',
            'kode_penjamin' => '4',
            'nama_penjamin' => 'Inhealth Indemity',
            'keterangan' => 'Poli API - Inhealth Indemity - ext-1 - Nama Pasien',
        ]);
        $this->assertDatabaseHas('simrs_import_pendapatan', [
            'nomer_billing' => 'RJ-001',
            'penjamin' => 'Inhealth Indemity',
            'kode_penjamin' => 'Inhealth Indemity',
            'import_ke' => 'Invoice Pendapatan',
        ]);
    }

    public function test_invoice_description_omits_empty_parts_without_repeated_spaces(): void
    {
        $this->createRequiredCoas();
        $candidate = $this->candidate('ext-blank', 'RJ-BLANK', '', '');
        $candidate['nama_poli'] = '   ';
        $candidate['nomer_rekam_medis'] = '   ';

        $this->expectCandidates([$candidate]);
        $this->expectRevenueDetails('ext-blank');
        $this->logService->shouldReceive('log')->once();

        $result = $this->import(['ext-blank']);

        $this->assertTrue($result[0]['berhasil']);
        $this->assertDatabaseHas('faktur_penjualan', [
            'nomor_faktur' => 'RJ-BLANK',
            'nomer_rekam_medis' => '',
            'keterangan' => 'ext-blank',
        ]);
    }

    public function test_multiple_patients_with_same_guarantor_reuse_one_customer(): void
    {
        $this->createRequiredCoas();
        $candidates = [
            $this->candidate('ext-1', 'RJ-001', 'Inhealth Indemity', 'Pasien Satu'),
            $this->candidate('ext-2', 'RJ-002', 'Inhealth Indemity', 'Pasien Dua'),
        ];

        $this->expectCandidates($candidates);
        $this->expectRevenueDetails('ext-1');
        $this->expectRevenueDetails('ext-2');
        $this->logService->shouldReceive('log')->twice();

        $result = $this->import(['ext-1', 'ext-2']);

        $this->assertTrue(collect($result)->every(fn (array $row) => $row['berhasil']));
        $this->assertSame(1, DB::table('pelanggan')->count());
        $this->assertSame(1, DB::table('faktur_penjualan')->distinct()->count('pelanggan_id'));
        $this->assertDatabaseHas('faktur_penjualan', ['nomor_faktur' => 'RJ-001', 'nama_pasien' => 'Pasien Satu']);
        $this->assertDatabaseHas('faktur_penjualan', ['nomor_faktur' => 'RJ-002', 'nama_pasien' => 'Pasien Dua']);
    }

    public function test_import_reuses_customer_name_and_updates_changed_guarantor_code(): void
    {
        $this->createRequiredCoas();
        $pelangganId = DB::table('pelanggan')->insertGetId([
            'kode_pelanggan' => 'OLD',
            'nama_pelanggan' => 'Inhealth Indemity',
            'status_aktif' => false,
        ]);
        $candidate = $this->candidate('ext-1', 'RJ-001', 'Inhealth Indemity', 'Nama Pasien');

        $this->expectCandidates([$candidate]);
        $this->expectRevenueDetails('ext-1');
        $this->logService->shouldReceive('log')->once();

        $result = $this->import(['ext-1']);

        $this->assertTrue($result[0]['berhasil']);
        $this->assertDatabaseCount('pelanggan', 1);
        $this->assertDatabaseHas('pelanggan', [
            'id' => $pelangganId,
            'kode_pelanggan' => '4',
            'nama_pelanggan' => 'Inhealth Indemity',
            'status_aktif' => true,
        ]);
        $this->assertDatabaseHas('faktur_penjualan', [
            'nomor_faktur' => 'RJ-001',
            'pelanggan_id' => $pelangganId,
        ]);
    }

    public function test_negative_revenue_line_reverses_side_and_keeps_net_ledger_balanced(): void
    {
        $this->createRequiredCoas();
        $revenue = Coa::query()->where('kode', '440410001')->firstOrFail();

        $this->expectCandidates([$this->candidate()]);
        $this->candidateService->shouldReceive('getTagihanKunjungan')->once()->andReturn($this->tagihanPayload('ext-1', [
            [
                'nama' => 'Pelayanan',
                'qty' => 1.0,
                'harga' => 200_000.0,
                'jumlah' => 200_000.0,
                'dokterId' => null,
                'dokterNama' => null,
                'akunNomor' => '440410001',
            ],
            [
                'nama' => 'Koreksi',
                'qty' => 1.0,
                'harga' => -50_000.0,
                'jumlah' => -50_000.0,
                'dokterId' => null,
                'dokterNama' => null,
                'akunNomor' => '440410001',
            ],
        ]));
        $this->logService->shouldReceive('log')->once();

        $result = $this->import(['ext-1']);

        $this->assertTrue($result[0]['berhasil']);
        $this->assertDatabaseHas('faktur_penjualan', ['grandtotal' => 150_000]);
        $this->assertDatabaseHas('bukubesar', [
            'coa_id' => $revenue->id,
            'tipe_mutasi' => 'D',
            'nominal' => 50_000,
        ]);
    }

    public function test_invoice_detail_maps_active_pelaksana_by_dokter_id_or_name(): void
    {
        $this->createRequiredCoas();
        $active = Pelaksana::query()->create([
            'no_proyek' => '1_ALMIRA_SYAMSURI',
            'nama_pelaksana' => 'Almira Syamsuri, dr.',
            'status_aktif' => true,
        ]);
        Pelaksana::query()->create([
            'no_proyek' => '1_NOVIA',
            'nama_pelaksana' => 'Novia, dr.',
            'status_aktif' => false,
        ]);

        $this->expectCandidates([$this->candidate()]);
        $this->candidateService->shouldReceive('getTagihanKunjungan')->once()->andReturn($this->tagihanPayload('ext-1', [
            [
                'nama' => 'Konsultasi Dokter 1',
                'qty' => 1.0,
                'harga' => 10_000.0,
                'jumlah' => 10_000.0,
                'dokterId' => '1_ALMIRA_SYAMSURI',
                'dokterNama' => 'Almira Syamsuri, dr.',
                'akunNomor' => '440410001',
            ],
            [
                'nama' => 'Konsultasi Dokter 2',
                'qty' => 1.0,
                'harga' => 10_000.0,
                'jumlah' => 10_000.0,
                'dokterId' => 'uuid-dokter-almira',
                'dokterNama' => ' almira syamsuri, dr. ',
                'akunNomor' => '440410001',
            ],
            [
                'nama' => 'Tindakan Dokter Nonaktif',
                'qty' => 1.0,
                'harga' => 10_000.0,
                'jumlah' => 10_000.0,
                'dokterId' => '1_NOVIA',
                'dokterNama' => 'Novia, dr.',
                'akunNomor' => '440410001',
            ],
            [
                'nama' => 'Obat Farmasi',
                'qty' => 1.0,
                'harga' => 10_000.0,
                'jumlah' => 10_000.0,
                'dokterId' => null,
                'dokterNama' => null,
                'akunNomor' => '440410001',
            ],
        ]));
        $this->logService->shouldReceive('log')->once();

        $result = $this->import(['ext-1']);

        $this->assertTrue($result[0]['berhasil']);
        $this->assertSame(2, DB::table('faktur_penjualan_rinci')->where('pelaksana_id', $active->id)->count());
        $this->assertSame(2, DB::table('faktur_penjualan_rinci')
            ->where('pelaksana_id', $active->id)
            ->where('kode_proyek', '1_ALMIRA_SYAMSURI')
            ->count());
        $this->assertDatabaseHas('faktur_penjualan_rinci', [
            'pelaksana_id' => null,
            'kode_proyek' => 'Novia, dr.',
            'catatan' => 'Tindakan Dokter Nonaktif',
        ]);
        $this->assertDatabaseHas('faktur_penjualan_rinci', [
            'pelaksana_id' => null,
            'kode_proyek' => null,
            'catatan' => 'Obat Farmasi',
        ]);
    }

    public function test_import_preserves_tagihan_item_jumlah_across_multiple_tagihan_groups(): void
    {
        $this->createRequiredCoas();
        $this->createCoa('320203', 'Pendapatan lain-lain', 'Pendapatan');
        $this->createCoa('410002', 'IGD Periksa Dokter', 'Pendapatan');
        $this->createCoa('450000', 'Pendapatan Farmasi', 'Pendapatan');

        $candidate = [...$this->candidate('3d4000fa', '2608249JY0Z1', 'Umum', 'IZWAR QUSHAYYI, AN'), 'status_lanjut' => 'Rawat Jalan'];
        $this->expectCandidates([$candidate]);
        $this->candidateService->shouldReceive('getTagihanKunjungan')
            ->once()
            ->with('3d4000fa')
            ->andReturn([
                'kunjungan' => [
                    'kunjunganId' => '3d4000fa',
                    'nomorReg' => '2608249JY0Z1',
                    'rm' => '0143186',
                    'nama' => 'IZWAR QUSHAYYI, AN',
                    'total' => 40565.03,
                ],
                'tagihan' => [
                    [
                        'nomor' => '466938471076238',
                        'jumlah' => 40000.0,
                        'item' => [
                            [
                                'nama' => 'Karcis IGD',
                                'qty' => 1.0,
                                'harga' => 15000.0,
                                'jumlah' => 15000.0,
                                'dokterId' => 'dok-1',
                                'dokterNama' => 'dr. Dila Prasetya Belinda',
                                'akunNomor' => '320203',
                            ],
                            [
                                'nama' => 'Jasa Periksa IGD Malam',
                                'qty' => 1.0,
                                'harga' => 25000.0,
                                'jumlah' => 25000.0,
                                'dokterId' => 'dok-1',
                                'dokterNama' => 'dr. Dila Prasetya Belinda',
                                'akunNomor' => '410002',
                            ],
                        ],
                    ],
                    [
                        'nomor' => '467475067016159',
                        'jumlah' => 565.03,
                        'item' => [
                            [
                                'nama' => 'Antasida tab (G)',
                                'qty' => 3.0,
                                'harga' => 188.34,
                                'jumlah' => 565.03,
                                'dokterId' => null,
                                'dokterNama' => null,
                                'akunNomor' => '450000',
                            ],
                        ],
                    ],
                ],
            ]);
        $this->logService->shouldReceive('log')->once();

        $result = $this->import(['3d4000fa']);

        $this->assertTrue($result[0]['berhasil']);
        $this->assertDatabaseHas('faktur_penjualan', [
            'nomor_faktur' => '2608249JY0Z1',
            'grandtotal' => 40565.03,
        ]);
        $this->assertDatabaseHas('faktur_penjualan_rinci', [
            'catatan' => 'Antasida tab (G)',
            'kuantitas' => 3.0,
            'harga' => 188.34,
            'subtotal' => 565.03,
        ]);
    }

    public function test_invalid_receivable_coa_rolls_back_all_writes(): void
    {
        $bpjs = $this->createCoa('103000024', 'Piutang Pasien BPJS Kesehatan', 'Piutang Usaha', true, false);
        $this->createCoa('440410001', 'Pendapatan Poli', 'Pendapatan');
        $this->createMapping('2', 'BPJS', $bpjs);

        $this->expectCandidates([$this->candidate()]);
        $this->expectRevenueDetails('ext-1');
        $this->logService->shouldNotReceive('log');

        $result = $this->import(['ext-1']);

        $this->assertFalse($result[0]['berhasil']);
        $this->assertStringContainsString('COA pada mapping penjamin BPJS tidak aktif', $result[0]['alasan_gagal']);
        $this->assertNoImportWrites();
    }

    public function test_parent_coa_on_guarantor_mapping_rolls_back_all_writes(): void
    {
        $parent = $this->createCoa('103000024', 'Aset Lancar', 'Aset');
        $this->createCoa('103000024-1', 'Akun Mapping BPJS', 'Aset Lain', false, true, $parent->id);
        $this->createCoa('440410001', 'Pendapatan Poli', 'Pendapatan');
        $this->createMapping('2', 'BPJS', $parent);

        $this->expectCandidates([$this->candidate()]);
        $this->expectRevenueDetails('ext-1');
        $this->logService->shouldNotReceive('log');

        $result = $this->import(['ext-1']);

        $this->assertFalse($result[0]['berhasil']);
        $this->assertStringContainsString('bukan akun leaf', $result[0]['alasan_gagal']);
        $this->assertNoImportWrites();
    }

    public function test_manual_invoice_crud_persists_coa_and_synchronizes_ledger(): void
    {
        $this->createRequiredCoas();
        $receivable = Coa::query()->where('kode', '103000021')->firstOrFail();
        $revenue = Coa::query()->where('kode', '440410001')->firstOrFail();
        $customerId = DB::table('pelanggan')->insertGetId([
            'status_aktif' => true,
            'kode_pelanggan' => 'UMUM',
            'nama_pelanggan' => 'Pasien Umum',
        ]);
        $this->logService->shouldReceive('log')->times(3);

        $invoice = $this->invoiceService->create([
            'nomor_faktur' => 'INV-MANUAL-001',
            'tanggal_faktur' => '2026-09-10',
            'pelanggan_id' => $customerId,
            'akun_piutang_id' => $receivable->id,
            'nama_pasien' => 'Pasien Manual',
            'rincian' => [[
                'coa_id' => $revenue->id,
                'pelaksana_id' => null,
                'kuantitas' => 2,
                'harga' => 50_000,
                'catatan' => 'Tindakan manual',
            ]],
        ], 'Tester');

        $this->assertDatabaseHas('faktur_penjualan_rinci', [
            'faktur_penjualan_id' => $invoice->id,
            'coa_id' => $revenue->id,
            'subtotal' => 100_000,
        ]);
        $this->assertSame(2, DB::table('bukubesar')->where('sumber_id', $invoice->id)->count());

        $updated = $this->invoiceService->update($invoice, [
            'nomor_faktur' => 'INV-MANUAL-002',
            'tanggal_faktur' => '2026-09-11',
            'pelanggan_id' => $customerId,
            'akun_piutang_id' => $receivable->id,
            'nama_pasien' => 'Pasien Manual Update',
            'rincian' => [[
                'coa_id' => $revenue->id,
                'pelaksana_id' => null,
                'kuantitas' => 3,
                'harga' => 50_000,
                'catatan' => 'Tindakan diperbarui',
            ]],
        ], 'Tester');

        $this->assertSame('150000.00', $updated->grandtotal);
        $this->assertDatabaseHas('bukubesar', [
            'sumber_id' => $invoice->id,
            'nomer' => 'INV-MANUAL-002',
            'coa_id' => $revenue->id,
            'nominal' => 150_000,
            'tipe_mutasi' => 'K',
        ]);

        $this->invoiceService->delete($updated, 'Tester');
        $this->assertDatabaseMissing('faktur_penjualan', ['id' => $invoice->id]);
        $this->assertDatabaseMissing('bukubesar', ['sumber_id' => $invoice->id, 'sumber_transaksi' => 'Invoice Pendapatan']);
    }

    public function test_paid_invoice_cannot_be_edited_or_deleted(): void
    {
        $invoice = new FakturPenjualan;
        $invoice->id = 99;
        $invoice->sudah_terbayar = 1;

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Invoice sudah memiliki penerimaan');

        $this->invoiceService->ensureMutable($invoice);
    }

    public function test_imported_invoice_update_persists_editable_fields_and_delete_clears_import_marker(): void
    {
        $this->createRequiredCoas();
        $receivable = Coa::query()->where('kode', '103000021')->firstOrFail();
        $revenue = Coa::query()->where('kode', '440410001')->firstOrFail();
        $customerId = DB::table('pelanggan')->insertGetId([
            'status_aktif' => true,
            'kode_pelanggan' => 'UMUM',
            'nama_pelanggan' => 'Pasien Umum',
        ]);
        $otherCustomerId = DB::table('pelanggan')->insertGetId([
            'status_aktif' => true,
            'kode_pelanggan' => 'LAIN',
            'nama_pelanggan' => 'Penjamin Lain',
        ]);
        $executor = Pelaksana::query()->create([
            'no_proyek' => '2_DOKTER_UPDATE',
            'nama_pelaksana' => 'Dokter Update, Sp.A',
            'status_aktif' => true,
        ]);
        $this->logService->shouldReceive('log')->times(3);

        $invoice = $this->invoiceService->create([
            'nomor_faktur' => 'RJ-LOCKED',
            'tanggal_faktur' => '2026-09-10',
            'pelanggan_id' => $customerId,
            'akun_piutang_id' => $receivable->id,
            'nama_pasien' => 'Pasien API',
            'rincian' => [[
                'coa_id' => $revenue->id,
                'kuantitas' => 1,
                'harga' => 100_000,
                'catatan' => 'API detail',
            ]],
        ], 'Tester');
        $invoice->nomer_rawat = 'RJ-LOCKED';
        $invoice->save();
        DB::table('simrs_import_pendapatan')->insert([
            'nomer_billing' => 'RJ-LOCKED',
            'tanggal_reg' => '2026-09-10',
            'total_tagihan' => 100_000,
            'import_ke' => 'Invoice Pendapatan',
        ]);
        $detail = $invoice->rincian()->firstOrFail();
        $detail->kode_proyek = 'N/A';
        $detail->save();

        $updated = $this->invoiceService->update($invoice, [
            'nomor_faktur' => 'INV-EDITED-01',
            'tanggal_faktur' => '2026-09-11',
            'pelanggan_id' => $otherCustomerId,
            'akun_piutang_id' => $receivable->id,
            'nama_pasien' => 'Nama Diubah',
            'rincian' => [[
                'id' => $detail->id,
                'coa_id' => $revenue->id,
                'pelaksana_id' => $executor->id,
                'kode_proyek' => 'MALICIOUS-PROJECT',
                'kuantitas' => 2,
                'harga' => 100_000,
                'catatan' => 'API detail update',
            ]],
        ], 'Tester');

        $this->assertSame('INV-EDITED-01', $updated->nomor_faktur);
        $this->assertSame('Nama Diubah', $updated->nama_pasien);
        $this->assertSame($otherCustomerId, $updated->pelanggan_id);
        $this->assertDatabaseHas('simrs_import_pendapatan', ['nomer_billing' => 'RJ-LOCKED', 'total_tagihan' => 200_000]);
        $this->assertDatabaseHas('faktur_penjualan_rinci', [
            'faktur_penjualan_id' => $invoice->id,
            'pelaksana_id' => $executor->id,
            'kode_proyek' => '2_DOKTER_UPDATE',
        ]);

        $this->invoiceService->delete($updated, 'Tester');

        $this->assertDatabaseMissing('simrs_import_pendapatan', ['nomer_billing' => 'RJ-LOCKED']);
        $this->assertDatabaseHas('log_hapus_import_pendapatan', [
            'nomer' => 'RJ-LOCKED',
            'sumber_transaksi' => 'Invoice Pendapatan',
        ]);
    }

    public function test_mapping_uses_active_leaf_coa_regardless_of_type_and_postable_flag(): void
    {
        $selected = $this->createCoa('103000024-A', 'Akun Mapping BPJS', 'Aset Lain', false);
        $this->createCoa('103000024-B', ' piutang pasien bpjs kesehatan ', 'Piutang Usaha');
        $this->createCoa('440410001', 'Pendapatan Poli', 'Pendapatan', false);
        $this->createMapping('2', 'BPJS', $selected);

        $this->expectCandidates([$this->candidate()]);
        $this->expectRevenueDetails('ext-1');
        $this->logService->shouldReceive('log')->once();

        $result = $this->import(['ext-1']);

        $this->assertTrue($result[0]['berhasil']);
        $this->assertDatabaseHas('faktur_penjualan', [
            'nomor_faktur' => 'RJ-001',
            'akun_piutang_id' => $selected->id,
        ]);
    }

    public function test_missing_guarantor_mapping_only_fails_that_visit(): void
    {
        $umum = $this->createCoa('103000021', 'Piutang Pasien Umum', 'Piutang Usaha');
        $this->createCoa('103000024', 'Piutang Pasien BPJS Kesehatan', 'Piutang Usaha');
        $this->createCoa('440410001', 'Pendapatan Poli', 'Pendapatan');
        $this->createMapping('1', 'Umum', $umum);
        $candidates = [
            $this->candidate('ext-ok', 'RJ-OK', 'U/Px'),
            $this->candidate('ext-fail', 'RJ-FAIL', 'BPJS'),
        ];

        $this->expectCandidates($candidates);
        $this->expectRevenueDetails('ext-ok');
        $this->candidateService->shouldNotReceive('getTagihanKunjungan')->with('ext-fail');
        $this->logService->shouldReceive('log')->once();

        $result = $this->import(['ext-ok', 'ext-fail']);

        $this->assertTrue($result[0]['berhasil']);
        $this->assertFalse($result[1]['berhasil']);
        $this->assertSame(
            'Mapping akun piutang untuk penjamin BPJS layanan Rawat Jalan belum disetting.',
            $result[1]['alasan_gagal'],
        );
        $this->assertDatabaseHas('faktur_penjualan', ['nomor_faktur' => 'RJ-OK']);
        $this->assertDatabaseMissing('faktur_penjualan', ['nomor_faktur' => 'RJ-FAIL']);
    }

    public function test_missing_revenue_coa_only_fails_that_visit(): void
    {
        $this->createRequiredCoas();
        $this->expectCandidates([
            $this->candidate('ext-ok', 'RJ-OK'),
            $this->candidate('ext-fail', 'RJ-FAIL'),
        ]);
        $this->expectRevenueDetails('ext-ok');
        $this->candidateService->shouldReceive('getTagihanKunjungan')
            ->once()
            ->with('ext-fail')
            ->andReturn($this->tagihanPayload('ext-fail', [[
                'nama' => 'Tindakan Tanpa Mapping',
                'qty' => 1.0,
                'harga' => 100_000.0,
                'jumlah' => 100_000.0,
                'dokterId' => null,
                'dokterNama' => null,
                'akunNomor' => 'MISSING',
            ]]));
        $this->logService->shouldReceive('log')->once();

        $result = $this->import(['ext-ok', 'ext-fail']);

        $this->assertTrue($result[0]['berhasil']);
        $this->assertFalse($result[1]['berhasil']);
        $this->assertDatabaseHas('faktur_penjualan', ['nomor_faktur' => 'RJ-OK']);
        $this->assertDatabaseMissing('faktur_penjualan', ['nomor_faktur' => 'RJ-FAIL']);
    }

    public function test_duplicate_revenue_code_is_rejected_as_ambiguous(): void
    {
        $this->createRequiredCoas();
        $this->createCoa('440410001', 'Pendapatan Poli Duplikat', 'Pendapatan');

        $this->expectCandidates([$this->candidate()]);
        $this->expectRevenueDetails('ext-1');
        $this->logService->shouldNotReceive('log');

        $result = $this->import(['ext-1']);

        $this->assertFalse($result[0]['berhasil']);
        $this->assertSame(
            'Kode COA pendapatan tidak unik untuk akun: 440410001.',
            $result[0]['alasan_gagal'],
        );
        $this->assertNoImportWrites();
    }

    public function test_duplicate_visit_is_rejected_without_second_invoice(): void
    {
        $this->createRequiredCoas();
        DB::table('simrs_import_pendapatan')->insert([
            'nomer_billing' => 'RJ-001',
            'tanggal_reg' => '2026-08-15',
        ]);

        $this->expectCandidates([$this->candidate()]);
        $this->candidateService->shouldNotReceive('getTagihanKunjungan');
        $this->logService->shouldNotReceive('log');

        $result = $this->import(['ext-1']);

        $this->assertFalse($result[0]['berhasil']);
        $this->assertStringContainsString('sudah pernah diimport', $result[0]['alasan_gagal']);
        $this->assertSame(0, DB::table('faktur_penjualan')->count());
    }

    public function test_delete_removes_invoice_import_without_touching_journal_with_same_number(): void
    {
        $invoiceId = DB::table('faktur_penjualan')->insertGetId([
            'pelanggan_id' => 1,
            'akun_piutang_id' => 1,
            'nomor_faktur' => 'RJ-DELETE',
            'tanggal_faktur' => '2026-08-15',
            'grandtotal' => 100_000,
            'sudah_terbayar' => 0,
            'status_proses' => 0,
            'nama_pasien' => 'Pasien',
            'nomer_rawat' => 'RJ-DELETE',
            'tanggal_registrasi' => '2026-08-15',
        ]);
        DB::table('faktur_penjualan_rinci')->insert([
            'faktur_penjualan_id' => $invoiceId,
            'harga' => 100_000,
            'kuantitas' => 1,
            'subtotal' => 100_000,
        ]);
        DB::table('bukubesar')->insert([
            [
                'coa_id' => 1,
                'sumber_id' => $invoiceId,
                'tanggal' => '2026-08-15',
                'periode_tahun' => 2026,
                'periode_bulan' => 8,
                'nomer' => 'RJ-DELETE',
                'sumber_transaksi' => 'Invoice Pendapatan',
                'nominal' => 100_000,
                'tipe_mutasi' => 'D',
            ],
            [
                'coa_id' => 2,
                'sumber_id' => 99,
                'tanggal' => '2026-08-15',
                'periode_tahun' => 2026,
                'periode_bulan' => 8,
                'nomer' => 'RJ-DELETE',
                'sumber_transaksi' => 'Jurnal Umum',
                'nominal' => 100_000,
                'tipe_mutasi' => 'D',
            ],
        ]);
        DB::table('jurnal_umum')->insert([
            'id' => 99,
            'nomer' => 'RJ-DELETE',
            'tanggal' => '2026-08-15',
            'debit' => 100_000,
            'kredit' => 100_000,
        ]);
        DB::table('simrs_import_pendapatan')->insert([
            'nomer_billing' => 'RJ-DELETE',
            'tanggal_reg' => '2026-08-15',
            'import_ke' => 'Invoice Pendapatan',
        ]);

        $logService = Mockery::mock(LogAktifitasService::class);
        $logService->shouldReceive('log')->once();
        $service = new BridgingPendapatanService(new BukuBesarService, $logService);

        $result = $service->hapusBanyak(['RJ-DELETE'], 'Tester');

        $this->assertTrue($result[0]['berhasil']);
        $this->assertDatabaseMissing('faktur_penjualan', ['id' => $invoiceId]);
        $this->assertDatabaseMissing('faktur_penjualan_rinci', ['faktur_penjualan_id' => $invoiceId]);
        $this->assertDatabaseMissing('bukubesar', [
            'sumber_transaksi' => 'Invoice Pendapatan',
            'sumber_id' => $invoiceId,
        ]);
        $this->assertDatabaseMissing('simrs_import_pendapatan', ['nomer_billing' => 'RJ-DELETE']);
        $this->assertDatabaseHas('jurnal_umum', ['id' => 99, 'nomer' => 'RJ-DELETE']);
        $this->assertDatabaseHas('bukubesar', [
            'sumber_transaksi' => 'Jurnal Umum',
            'sumber_id' => 99,
        ]);
    }

    private function createRequiredCoas(): void
    {
        $umum = $this->createCoa('103000021', 'Piutang Pasien Umum', 'Piutang Usaha');
        $bpjs = $this->createCoa('103000024', 'Piutang Pasien BPJS Kesehatan', 'Piutang Usaha');
        $asuransi = $this->createCoa('103000022', 'Piutang Asuransi (Non BPJS Kesehatan)', 'Piutang Usaha');
        $this->createCoa('440410001', 'Pendapatan Poli', 'Pendapatan');
        $this->createDefaultMappings($umum, $bpjs, $asuransi);
    }

    private function createDefaultMappings(Coa $umum, Coa $bpjs, Coa $asuransi): void
    {
        $this->createMapping('1', 'Umum', $umum);
        $this->createMapping('2', 'BPJS', $bpjs);
        $this->createMapping('3', 'Asuransi ABC', $asuransi);
        $this->createMapping('4', 'Inhealth Indemity', $asuransi);
    }

    private function createMapping(string $penjaminId, string $namaPenjamin, Coa $coa): void
    {
        $this->createMappingForLayanan($penjaminId, $namaPenjamin, $coa, 'rawat_jalan');
    }

    private function createMappingForLayanan(
        string $penjaminId,
        string $namaPenjamin,
        Coa $coa,
        string $jenisLayanan,
    ): void {
        MappingPenjaminPiutang::query()->create([
            'penjamin_id' => $penjaminId,
            'nama_penjamin' => $namaPenjamin,
            'jenis_layanan' => $jenisLayanan,
            'coa_id' => $coa->id,
        ]);
    }

    private function expectCandidates(array $candidates): void
    {
        $this->candidateService
            ->shouldReceive('getKandidatUntukImpor')
            ->once()
            ->with('rawat_jalan', '2026-08-15', '2026-08-15', null, null, null)
            ->andReturn(collect($candidates));
    }

    private function expectRevenueDetails(string $externalId): void
    {
        $this->candidateService
            ->shouldReceive('getTagihanKunjungan')
            ->once()
            ->with($externalId)
            ->andReturn($this->tagihanPayload($externalId, [[
                'nama' => 'Tindakan Poli',
                'qty' => 1.0,
                'harga' => 100_000.0,
                'jumlah' => 100_000.0,
                'dokterId' => null,
                'dokterNama' => null,
                'kelompokTagihanId' => '0207',
                'kelompokTagihanNama' => 'Pemeriksaan',
                'akunNomor' => '440410001',
                'akunNama' => 'Pendapatan Poli',
            ]]));
    }

    private function tagihanPayload(string $kunjunganId, array $items): array
    {
        return [
            'kunjungan' => [
                'kunjunganId' => $kunjunganId,
                'total' => round((float) collect($items)->sum('jumlah'), 2),
            ],
            'tagihan' => [[
                'nomor' => 'TAG-'.$kunjunganId,
                'jumlah' => round((float) collect($items)->sum('jumlah'), 2),
                'item' => $items,
            ]],
        ];
    }

    private function import(array $externalIds): array
    {
        return $this->service->imporBanyak(
            $externalIds,
            'rawat_jalan',
            '2026-08-15',
            '2026-08-15',
            null,
            null,
            null,
            'Tester',
        );
    }

    private function candidate(
        string $externalId = 'ext-1',
        string $noRawat = 'RJ-001',
        string $penjamin = 'BPJS',
        string $namaPasien = 'Pasien API',
    ): array {
        return [
            'external_id' => $externalId,
            'no_rawat' => $noRawat,
            'tanggal_registrasi' => '2026-08-15 09:30:45',
            'nama_pasien' => $namaPasien,
            'nomer_rekam_medis' => ' RM-001 ',
            'nama_dokter' => 'Dokter API',
            'nama_poli' => 'Poli API',
            'status_lanjut' => 'Rawat Jalan',
            'penjamin' => $penjamin,
        ];
    }

    private function createCoa(
        string $kode,
        string $nama,
        string $tipe,
        bool $isPostable = true,
        bool $aktif = true,
        ?int $parentCoa = null,
    ): Coa {
        return Coa::query()->create([
            'status_aktif' => $aktif ? 1 : 0,
            'parent_coa' => $parentCoa,
            'tipe_coa' => $tipe,
            'kode' => $kode,
            'nama' => $nama,
            'is_postable' => $isPostable,
        ]);
    }

    private function assertNoImportWrites(): void
    {
        $this->assertSame(0, DB::table('pelanggan')->count());
        $this->assertSame(0, DB::table('faktur_penjualan')->count());
        $this->assertSame(0, DB::table('faktur_penjualan_rinci')->count());
        $this->assertSame(0, DB::table('bukubesar')->count());
        $this->assertSame(0, DB::table('simrs_import_pendapatan')->count());
    }

    private function prepareTables(): void
    {
        Schema::create('coa', function (Blueprint $table): void {
            $table->increments('id');
            $table->unsignedInteger('parent_coa')->nullable();
            $table->unsignedTinyInteger('status_aktif')->default(1);
            $table->string('tipe_coa')->nullable();
            $table->string('kode');
            $table->string('nama')->nullable();
            $table->boolean('is_postable')->default(true);
            $table->timestamps();
        });

        Schema::create('mapping_penjamin_piutang', function (Blueprint $table): void {
            $table->increments('id');
            $table->string('penjamin_id');
            $table->string('nama_penjamin');
            $table->string('jenis_layanan')->default('rawat_jalan');
            $table->unsignedInteger('coa_id');
            $table->timestamps();
            $table->unique(['penjamin_id', 'jenis_layanan']);
        });

        Schema::create('pelanggan', function (Blueprint $table): void {
            $table->increments('id');
            $table->boolean('status_aktif')->default(true);
            $table->string('kode_pelanggan');
            $table->string('nama_pelanggan')->unique();
            $table->timestamps();
        });

        Schema::create('faktur_penjualan', function (Blueprint $table): void {
            $table->increments('id');
            $table->unsignedInteger('pelanggan_id');
            $table->unsignedInteger('akun_piutang_id')->nullable();
            $table->string('nomor_faktur');
            $table->date('tanggal_faktur');
            $table->text('keterangan')->nullable();
            $table->decimal('grandtotal', 15, 2)->default(0);
            $table->decimal('sudah_terbayar', 15, 2)->default(0);
            $table->unsignedTinyInteger('status_proses')->default(0);
            $table->string('created_by')->nullable();
            $table->string('updated_by')->nullable();
            $table->string('nama_poli')->nullable();
            $table->string('nama_dokter')->nullable();
            $table->string('nama_pasien')->default('');
            $table->string('nomer_rawat')->default('');
            $table->string('nomer_rekam_medis')->nullable();
            $table->date('tanggal_registrasi');
            $table->string('kode_penjamin')->nullable();
            $table->string('nama_penjamin')->nullable();
            $table->timestamps();
        });

        Schema::create('faktur_penjualan_rinci', function (Blueprint $table): void {
            $table->increments('id');
            $table->unsignedInteger('faktur_penjualan_id');
            $table->unsignedInteger('pelaksana_id')->nullable();
            $table->string('kode_proyek')->nullable();
            $table->unsignedInteger('coa_id')->nullable();
            $table->decimal('kuantitas', 15, 2)->default(0);
            $table->decimal('harga', 15, 2)->default(0);
            $table->decimal('subtotal', 15, 2)->default(0);
            $table->text('catatan')->nullable();
            $table->timestamps();
        });

        Schema::create('penerimaan_penjualan_rinci', function (Blueprint $table): void {
            $table->increments('id');
            $table->unsignedInteger('faktur_penjualan_id');
            $table->decimal('nominal_bayar', 15, 2)->default(0);
        });

        Schema::create('pelaksana', function (Blueprint $table): void {
            $table->increments('id');
            $table->string('no_proyek')->unique();
            $table->string('nama_pelaksana');
            $table->boolean('status_aktif')->default(true);
            $table->timestamps();
        });

        Schema::create('bukubesar', function (Blueprint $table): void {
            $table->increments('id');
            $table->unsignedInteger('coa_id');
            $table->unsignedInteger('sumber_id');
            $table->date('tanggal');
            $table->unsignedSmallInteger('periode_tahun');
            $table->unsignedTinyInteger('periode_bulan');
            $table->string('nomer');
            $table->string('sumber_transaksi');
            $table->decimal('nominal', 15, 2);
            $table->string('tipe_mutasi', 1);
            $table->text('keterangan')->nullable();
            $table->timestamps();
        });

        Schema::create('simrs_import_pendapatan', function (Blueprint $table): void {
            $table->increments('id');
            $table->string('nomer_billing');
            $table->date('tanggal_reg')->nullable();
            $table->string('user_importer')->nullable();
            $table->dateTime('import_time')->nullable();
            $table->string('dokter')->nullable();
            $table->string('nama_pasien')->nullable();
            $table->string('penjamin')->nullable();
            $table->string('poli')->nullable();
            $table->string('status_layanan')->nullable();
            $table->decimal('total_tagihan', 15, 2)->default(0);
            $table->string('kode_penjamin')->nullable();
            $table->string('import_ke')->nullable();
        });

        Schema::create('jurnal_umum', function (Blueprint $table): void {
            $table->increments('id');
            $table->string('nomer');
            $table->date('tanggal');
            $table->text('keterangan')->nullable();
            $table->decimal('debit', 15, 2)->default(0);
            $table->decimal('kredit', 15, 2)->default(0);
            $table->timestamps();
        });

        Schema::create('log_hapus_import_pendapatan', function (Blueprint $table): void {
            $table->increments('log_hapus_import_pendapatan_id');
            $table->string('nomer');
            $table->string('dihapus_oleh');
            $table->dateTime('created_at');
            $table->string('sumber_transaksi')->nullable();
        });
    }
}
