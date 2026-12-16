<?php

namespace Tests\Feature;

use App\Models\AccessModule;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\TestCase;

class PembayaranPembelianRekapTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::disableForeignKeyConstraints();
        foreach ([
            'preferensi_perusahaan',
            'pembayaran_pembelian_rinci',
            'pembayaran_pembelian',
            'faktur_pembelian',
            'coa',
            'supplier',
            'role_permissions',
            'access_modules',
            'roles',
            'users',
        ] as $table) {
            Schema::dropIfExists($table);
        }
        Schema::enableForeignKeyConstraints();

        Schema::create('roles', function (Blueprint $table) {
            $table->increments('id');
            $table->string('nama');
            $table->string('kode')->unique();
            $table->text('deskripsi')->nullable();
            $table->boolean('is_system')->default(false);
            $table->timestamps();
        });

        Schema::create('access_modules', function (Blueprint $table) {
            $table->increments('id');
            $table->string('kode')->unique();
            $table->string('nama');
            $table->string('group_nama');
            $table->unsignedInteger('urutan')->default(0);
            $table->timestamps();
        });

        Schema::create('role_permissions', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('role_id');
            $table->unsignedInteger('access_module_id');
            $table->boolean('can_view')->default(false);
            $table->boolean('can_create')->default(false);
            $table->boolean('can_update')->default(false);
            $table->boolean('can_delete')->default(false);
            $table->timestamps();
        });

        Schema::create('users', function (Blueprint $table) {
            $table->increments('id');
            $table->string('name');
            $table->string('nama_lengkap')->nullable();
            $table->string('jabatan')->nullable();
            $table->string('profile_picture')->nullable();
            $table->string('email')->unique();
            $table->unsignedInteger('role_id')->nullable();
            $table->timestamp('email_verified_at')->nullable();
            $table->string('password');
            $table->rememberToken();
            $table->timestamps();
        });

        Schema::create('preferensi_perusahaan', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('coa_id')->nullable();
            $table->string('nama_perusahaan')->nullable();
            $table->string('logo_rs')->nullable();
            $table->string('ttd_kabag')->nullable();
            $table->string('ttd_direktur')->nullable();
            $table->timestamps();
        });

        Schema::create('supplier', function (Blueprint $table) {
            $table->id();
            $table->boolean('status_aktif')->default(true);
            $table->string('kode_supplier')->nullable();
            $table->string('nama_supplier');
            $table->timestamps();
        });

        Schema::create('coa', function (Blueprint $table) {
            $table->id();
            $table->boolean('status_aktif')->default(true);
            $table->unsignedBigInteger('parent_coa')->nullable();
            $table->string('tipe_coa')->nullable();
            $table->string('kode');
            $table->string('nama');
            $table->text('deskripsi')->nullable();
            $table->boolean('is_postable')->default(true);
            $table->timestamps();
        });

        Schema::create('faktur_pembelian', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('supplier_id')->nullable();
            $table->string('nomer_faktur');
            $table->date('tanggal_faktur')->nullable();
            $table->decimal('grandtotal', 15, 2)->default(0);
            $table->decimal('sudah_terbayar', 15, 2)->default(0);
            $table->string('status_proses')->nullable();
            $table->string('kode_bangsal')->nullable();
            $table->string('kategori_faktur')->nullable();
            $table->string('keterangan')->nullable();
            $table->timestamps();
        });

        Schema::create('pembayaran_pembelian', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('supplier_id');
            $table->unsignedBigInteger('akun_bank_id');
            $table->unsignedBigInteger('akun_hutang_id');
            $table->unsignedBigInteger('akun_potongan_admin_id')->nullable();
            $table->string('nomer_pembayaran');
            $table->date('tanggal');
            $table->decimal('total_bayar', 15, 2)->default(0);
            $table->decimal('potongan_admin', 15, 2)->default(0);
            $table->string('keterangan')->nullable();
            $table->string('created_by')->nullable();
            $table->string('updated_by')->nullable();
            $table->timestamps();
        });

        Schema::create('pembayaran_pembelian_rinci', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('pembayaran_pembelian_id');
            $table->unsignedBigInteger('faktur_pembelian_id');
            $table->decimal('nominal_bayar', 15, 2)->default(0);
            $table->timestamps();
        });
    }

    protected function tearDown(): void
    {
        Schema::disableForeignKeyConstraints();
        foreach ([
            'preferensi_perusahaan',
            'pembayaran_pembelian_rinci',
            'pembayaran_pembelian',
            'faktur_pembelian',
            'coa',
            'supplier',
            'role_permissions',
            'access_modules',
            'roles',
            'users',
        ] as $table) {
            Schema::dropIfExists($table);
        }
        Schema::enableForeignKeyConstraints();

        parent::tearDown();
    }

    public function test_unauthorized_user_gets_403_on_rekap_endpoints(): void
    {
        $dataset = $this->seedDataset();
        $unauthorizedUser = $this->createUserWithPermissions([]);

        $this->actingAs($unauthorizedUser)
            ->get(route('pembelian.pembayaran.rekap'))
            ->assertForbidden();

        $this->actingAs($unauthorizedUser)
            ->getJson(route('pembelian.pembayaran.rekap.rincian', $dataset['pembayaran1Id']))
            ->assertForbidden();

        $this->actingAs($unauthorizedUser)
            ->getJson(route('pembelian.pembayaran.rekap.rincian-bulk'))
            ->assertForbidden();

        $this->actingAs($unauthorizedUser)
            ->get(route('pembelian.pembayaran.rekap.export-excel', [
                'startDate' => '2026-12-01',
                'endDate' => '2026-12-31',
            ]))
            ->assertForbidden();
    }

    public function test_index_supports_supplier_and_akun_bank_filters_shows_nominal_bank_and_links_to_rekap(): void
    {
        $dataset = $this->seedDataset();
        $user = $this->createUserWithPermissions([
            'pembelian.pembayaran' => ['view' => true, 'update' => true],
        ]);

        $indexResponse = $this->actingAs($user)
            ->get(route('pembelian.pembayaran.index', [
                'startDate' => '2026-12-01',
                'endDate' => '2026-12-31',
                'supplierIds' => [$dataset['supplierAId']],
                'akunBankIds' => [$dataset['bankAId']],
            ]));

        $indexResponse->assertOk();
        $indexResponse->assertSee('Rekap Pembayaran');
        $indexResponse->assertSee('supplierIds[]', false);
        $indexResponse->assertSee('akunBankIds[]', false);

        // Pembayaran 1 has total_bayar = 739,260 and potongan_admin = 2,500 -> Nominal Bank = 736,760
        $dataTableResponse = $this->actingAs($user)
            ->getJson(route('pembelian.pembayaran.load-data', [
                'startDate' => '2026-12-01',
                'endDate' => '2026-12-31',
                'supplierIds' => [$dataset['supplierAId']],
                'akunBankIds' => [$dataset['bankAId']],
                'search' => ['value' => '', 'regex' => 'false'],
            ]));

        $dataTableResponse->assertOk();
        $rows = $dataTableResponse->json('data');
        $this->assertCount(1, $rows);
        $this->assertSame('PB-1239', $rows[0]['nomer_pembayaran']);
        $this->assertSame('736.760', $rows[0]['total_bayar_display']);
        $this->assertSame('2.500', $rows[0]['potongan_admin_display']);

        $csvResponse = $this->actingAs($user)
            ->get(route('pembelian.pembayaran.export-csv', [
                'startDate' => '2026-12-01',
                'endDate' => '2026-12-31',
                'supplierIds' => [$dataset['supplierAId']],
                'akunBankIds' => [$dataset['bankAId']],
            ]));

        $csvResponse->assertOk();
        $csvContent = $csvResponse->streamedContent();
        $this->assertStringContainsString('PB-1239', $csvContent);
        $this->assertStringContainsString('736760', $csvContent);
        $this->assertStringNotContainsString('PB-1240', $csvContent);
    }

    public function test_rekap_page_renders_filtered_rows_nominal_bank_and_permission_aware_links(): void
    {
        $dataset = $this->seedDataset();

        $editorUser = $this->createUserWithPermissions([
            'pembelian.pembayaran' => ['view' => true, 'update' => true],
            'pembelian.invoice' => ['view' => true],
        ]);

        $response = $this->actingAs($editorUser)
            ->get(route('pembelian.pembayaran.rekap', [
                'startDate' => '2026-12-01',
                'endDate' => '2026-12-31',
            ]));

        $response->assertOk();
        $response->assertSeeInOrder(['PB-1240', 'PB-1239']);
        $response->assertSee('12.500.000,00');
        $response->assertSee('736.760,00');
        $response->assertDontSee('Grand Total');
        $response->assertSee(route('pembelian.pembayaran.edit', $dataset['pembayaran1Id']), false);

        // View-only user without update permission should NOT get edit links
        $viewerUser = $this->createUserWithPermissions([
            'pembelian.pembayaran' => ['view' => true, 'update' => false],
        ]);

        $viewerResponse = $this->actingAs($viewerUser)
            ->get(route('pembelian.pembayaran.rekap', [
                'startDate' => '2026-12-01',
                'endDate' => '2026-12-31',
            ]));

        $viewerResponse->assertOk();
        $viewerResponse->assertSee('PB-1239');
        $viewerResponse->assertDontSee(route('pembelian.pembayaran.edit', $dataset['pembayaran1Id']), false);
    }

    public function test_rekap_search_matches_header_and_nomer_faktur_and_sets_auto_expand_ids(): void
    {
        $dataset = $this->seedDataset();
        $user = $this->createUserWithPermissions([
            'pembelian.pembayaran' => ['view' => true],
        ]);

        // Search by nomer_faktur should auto-expand the matched pembayaran
        $responseFaktur = $this->actingAs($user)
            ->get(route('pembelian.pembayaran.rekap', [
                'startDate' => '2026-12-01',
                'endDate' => '2026-12-31',
                'search' => 'FK-B-001',
            ]));

        $responseFaktur->assertOk();
        $responseFaktur->assertSee('PB-1240');
        $responseFaktur->assertDontSee('PB-1239');
        $responseFaktur->assertViewHas('autoExpandIds', [$dataset['pembayaran2Id']]);

        // Search by nomer_pembayaran matches header only -> autoExpandIds stays empty
        $responseHeader = $this->actingAs($user)
            ->get(route('pembelian.pembayaran.rekap', [
                'startDate' => '2026-12-01',
                'endDate' => '2026-12-31',
                'search' => 'PB-1239',
            ]));

        $responseHeader->assertOk();
        $responseHeader->assertSee('PB-1239');
        $responseHeader->assertDontSee('PB-1240');
        $responseHeader->assertViewHas('autoExpandIds', []);
    }

    public function test_rekap_rincian_and_bulk_return_sorted_details_and_conditional_potongan_admin(): void
    {
        $dataset = $this->seedDataset();

        $userWithInvoice = $this->createUserWithPermissions([
            'pembelian.pembayaran' => ['view' => true],
            'pembelian.invoice' => ['view' => true],
        ]);

        // Pembayaran 2 has potongan_admin = 0 and 2 fakturs inserted out-of-order
        $responseNoPotongan = $this->actingAs($userWithInvoice)
            ->getJson(route('pembelian.pembayaran.rekap.rincian', $dataset['pembayaran2Id']));

        $responseNoPotongan->assertOk()
            ->assertJsonPath('data.has_potongan_admin', false)
            ->assertJsonPath('data.total_display', '12.500.000,00')
            ->assertJsonPath('data.items.0.nomer_faktur', 'FK-B-001')
            ->assertJsonPath('data.items.0.tanggal_faktur', '2026-11-10')
            ->assertJsonPath('data.items.1.nomer_faktur', 'FK-B-002')
            ->assertJsonPath('data.items.1.tanggal_faktur', '2026-11-24');

        $this->assertNotNull($responseNoPotongan->json('data.items.0.faktur_link'));

        // Pembayaran 1 has total_bayar = 739,260 and potongan_admin = 2,500 -> displayed in parentheses (2.500,00), Total = 736.760,00
        $responseWithPotongan = $this->actingAs($userWithInvoice)
            ->getJson(route('pembelian.pembayaran.rekap.rincian', $dataset['pembayaran1Id']));

        $responseWithPotongan->assertOk()
            ->assertJsonPath('data.has_potongan_admin', true)
            ->assertJsonPath('data.potongan_admin', -2500)
            ->assertJsonPath('data.potongan_admin_display', '(2.500,00)')
            ->assertJsonPath('data.akun_potongan_admin_display', '419.02 - Potongan Biaya Admin Supplier')
            ->assertJsonPath('data.total', 736760)
            ->assertJsonPath('data.total_display', '736.760,00');

        // User without invoice view gets null faktur_link
        $userWithoutInvoice = $this->createUserWithPermissions([
            'pembelian.pembayaran' => ['view' => true],
            'pembelian.invoice' => ['view' => false],
        ]);

        $this->actingAs($userWithoutInvoice)
            ->getJson(route('pembelian.pembayaran.rekap.rincian', $dataset['pembayaran2Id']))
            ->assertOk()
            ->assertJsonPath('data.items.0.faktur_link', null);

        // Bulk endpoint returns map keyed by pembayaran ID
        $bulkResponse = $this->actingAs($userWithInvoice)
            ->getJson(route('pembelian.pembayaran.rekap.rincian-bulk', [
                'startDate' => '2026-12-01',
                'endDate' => '2026-12-31',
            ]));

        $bulkResponse->assertOk();
        $bulkData = $bulkResponse->json('data');
        $this->assertArrayHasKey((string) $dataset['pembayaran1Id'], $bulkData);
        $this->assertArrayHasKey((string) $dataset['pembayaran2Id'], $bulkData);
    }

    public function test_export_excel_builds_expanded_grouped_sheet_without_grand_total_and_ignores_search(): void
    {
        $dataset = $this->seedDataset();
        $user = $this->createUserWithPermissions([
            'pembelian.pembayaran' => ['view' => true],
        ]);

        // Even if search parameter is supplied, export must ignore it and export all rows matching date/supplier/bank
        $response = $this->actingAs($user)
            ->get(route('pembelian.pembayaran.rekap.export-excel', [
                'startDate' => '2026-12-01',
                'endDate' => '2026-12-31',
                'search' => 'FK-B-001',
            ]));

        $response->assertOk();
        $this->assertStringContainsString(
            'rekap-pembayaran-pembelian-20261201-20261231.xlsx',
            (string) $response->headers->get('content-disposition'),
        );

        $file = $response->getFile();
        $spreadsheet = IOFactory::load($file->getPathname());
        $this->assertSame(1, $spreadsheet->getSheetCount());

        $sheet = $spreadsheet->getActiveSheet();
        $this->assertFalse($sheet->getShowSummaryBelow());

        // Row 1: Table header
        $this->assertSame('Nomor', $sheet->getCell('A1')->getValue());
        $this->assertSame('Tanggal', $sheet->getCell('B1')->getValue());
        $this->assertSame('Supplier', $sheet->getCell('C1')->getValue());
        $this->assertSame('Akun Bank', $sheet->getCell('D1')->getValue());
        $this->assertSame('Jumlah Pembayaran', $sheet->getCell('E1')->getValue());
        $this->assertSame('Keterangan', $sheet->getCell('F1')->getValue());

        // Row 2: Pembayaran 2 (2026-12-09, DESC order), potongan_admin = 0
        $this->assertSame('PB-1240', $sheet->getCell('A2')->getValue());
        $this->assertSame(12500000.0, (float) $sheet->getCell('E2')->getValue());
        $this->assertSame(0, $sheet->getRowDimension(2)->getOutlineLevel());

        // Row 3: Sub-header (no extra columns in C & D, outline level 1, visible = true -> default expanded)
        $this->assertSame('No. Faktur', $sheet->getCell('A3')->getValue());
        $this->assertSame('Tanggal', $sheet->getCell('B3')->getValue());
        $this->assertSame('', (string) $sheet->getCell('C3')->getValue());
        $this->assertSame('', (string) $sheet->getCell('D3')->getValue());
        $this->assertSame('Rincian Pembayaran', $sheet->getCell('E3')->getValue());
        $this->assertSame(1, $sheet->getRowDimension(3)->getOutlineLevel());
        $this->assertTrue($sheet->getRowDimension(3)->getVisible());

        // Row 4-5: Detail faktur (sorted tanggal_faktur ASC)
        $this->assertSame('FK-B-001', $sheet->getCell('A4')->getValue());
        $this->assertSame('2026-11-10', $sheet->getCell('B4')->getValue());
        $this->assertSame('', (string) $sheet->getCell('C4')->getValue());
        $this->assertSame('', (string) $sheet->getCell('D4')->getValue());
        $this->assertSame(7500000.0, (float) $sheet->getCell('E4')->getValue());
        $this->assertSame(1, $sheet->getRowDimension(4)->getOutlineLevel());
        $this->assertTrue($sheet->getRowDimension(4)->getVisible());

        $this->assertSame('FK-B-002', $sheet->getCell('A5')->getValue());
        $this->assertSame('2026-11-24', $sheet->getCell('B5')->getValue());
        $this->assertSame(5000000.0, (float) $sheet->getCell('E5')->getValue());

        // Row 6: Total for Pembayaran 2 (no Potongan Admin row since potongan_admin = 0)
        $this->assertSame('Total', $sheet->getCell('D6')->getValue());
        $this->assertSame('=SUM(E4:E5)', $sheet->getCell('E6')->getValue());
        $this->assertSame(12500000.0, (float) $sheet->getCell('E6')->getCalculatedValue());
        $this->assertSame(1, $sheet->getRowDimension(6)->getOutlineLevel());
        $this->assertTrue($sheet->getRowDimension(6)->getVisible());

        // Row 7: Pembayaran 1 (2026-12-02) included because search is ignored; header shows Nominal Bank = 736,760
        $this->assertSame('PB-1239', $sheet->getCell('A7')->getValue());
        $this->assertSame(736760.0, (float) $sheet->getCell('E7')->getValue());
        $this->assertSame(0, $sheet->getRowDimension(7)->getOutlineLevel());

        // Row 8: Sub-header, Row 9: Faktur (739,260), Row 10: Potongan Admin (-2,500), Row 11: Total (=SUM -> 736,760)
        $this->assertSame('No. Faktur', $sheet->getCell('A8')->getValue());
        $this->assertSame('FK-A-001', $sheet->getCell('A9')->getValue());
        $this->assertSame(739260.0, (float) $sheet->getCell('E9')->getValue());
        $this->assertSame('Potongan Admin (419.02 - Potongan Biaya Admin Supplier)', $sheet->getCell('D10')->getValue());
        $this->assertSame(-2500.0, (float) $sheet->getCell('E10')->getValue());
        $this->assertSame('#,##0.00_);(#,##0.00);0.00_)', $sheet->getStyle('E10')->getNumberFormat()->getFormatCode());
        $this->assertSame(1, $sheet->getRowDimension(10)->getOutlineLevel());
        $this->assertTrue($sheet->getRowDimension(10)->getVisible());

        $this->assertSame('Total', $sheet->getCell('D11')->getValue());
        $this->assertSame('=SUM(E9:E10)', $sheet->getCell('E11')->getValue());
        $this->assertSame(736760.0, (float) $sheet->getCell('E11')->getCalculatedValue());
        $this->assertSame(11, $sheet->getHighestRow());

        $spreadsheet->disconnectWorksheets();

        // Verify Excel export DOES respect supplierIds filter
        $filteredResponse = $this->actingAs($user)
            ->get(route('pembelian.pembayaran.rekap.export-excel', [
                'startDate' => '2026-12-01',
                'endDate' => '2026-12-31',
                'supplierIds' => [$dataset['supplierAId']],
            ]));

        $filteredResponse->assertOk();
        $filteredSpreadsheet = IOFactory::load($filteredResponse->getFile()->getPathname());
        $filteredSheet = $filteredSpreadsheet->getActiveSheet();

        $this->assertSame('PB-1239', $filteredSheet->getCell('A2')->getValue());
        $this->assertSame('Total', $filteredSheet->getCell('D6')->getValue());
        $this->assertSame(736760.0, (float) $filteredSheet->getCell('E6')->getCalculatedValue());
        $this->assertSame(6, $filteredSheet->getHighestRow());
        $filteredSpreadsheet->disconnectWorksheets();
    }

    /**
     * @param  array<string, array{view?: bool, create?: bool, update?: bool, delete?: bool}>  $moduleGrants
     */
    private function createUserWithPermissions(array $moduleGrants): User
    {
        $role = Role::query()->create([
            'nama' => 'Test Role '.uniqid(),
            'kode' => 'test_role_'.uniqid(),
            'is_system' => false,
        ]);

        foreach ($moduleGrants as $kode => $actions) {
            $module = AccessModule::query()->firstOrCreate(
                ['kode' => $kode],
                [
                    'nama' => $kode,
                    'group_nama' => 'Pembelian',
                    'urutan' => 1,
                ],
            );

            RolePermission::query()->create([
                'role_id' => $role->id,
                'access_module_id' => $module->id,
                'can_view' => (bool) ($actions['view'] ?? false),
                'can_create' => (bool) ($actions['create'] ?? false),
                'can_update' => (bool) ($actions['update'] ?? false),
                'can_delete' => (bool) ($actions['delete'] ?? false),
            ]);
        }

        return User::query()->create([
            'name' => 'Tester '.uniqid(),
            'email' => 'tester-'.uniqid().'@example.test',
            'password' => Hash::make('secret'),
            'role_id' => $role->id,
        ]);
    }

    /**
     * @return array<string, int>
     */
    private function seedDataset(): array
    {
        $supplierAId = DB::table('supplier')->insertGetId([
            'status_aktif' => true,
            'kode_supplier' => 'SUP01',
            'nama_supplier' => 'PT Kimia Farma Trading',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $supplierBId = DB::table('supplier')->insertGetId([
            'status_aktif' => true,
            'kode_supplier' => 'SUP02',
            'nama_supplier' => 'PT Enseval Putera Megatrading',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $bankAId = DB::table('coa')->insertGetId([
            'status_aktif' => true,
            'kode' => '112.01.01',
            'nama' => 'Bank BSI Operasional',
            'is_postable' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $bankBId = DB::table('coa')->insertGetId([
            'status_aktif' => true,
            'kode' => '112.01.02',
            'nama' => 'Bank Mandiri Operasional',
            'is_postable' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $hutangId = DB::table('coa')->insertGetId([
            'status_aktif' => true,
            'kode' => '211.01',
            'nama' => 'Hutang Usaha Farmasi',
            'is_postable' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $potonganId = DB::table('coa')->insertGetId([
            'status_aktif' => true,
            'kode' => '419.02',
            'nama' => 'Potongan Biaya Admin Supplier',
            'is_postable' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $fakturA1 = DB::table('faktur_pembelian')->insertGetId([
            'supplier_id' => $supplierAId,
            'nomer_faktur' => 'FK-A-001',
            'tanggal_faktur' => '2026-11-05',
            'grandtotal' => 739260.00,
            'sudah_terbayar' => 739260.00,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // Insert later faktur first to verify ASC sorting by tanggal_faktur
        $fakturB2 = DB::table('faktur_pembelian')->insertGetId([
            'supplier_id' => $supplierBId,
            'nomer_faktur' => 'FK-B-002',
            'tanggal_faktur' => '2026-11-24',
            'grandtotal' => 5000000.00,
            'sudah_terbayar' => 5000000.00,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $fakturB1 = DB::table('faktur_pembelian')->insertGetId([
            'supplier_id' => $supplierBId,
            'nomer_faktur' => 'FK-B-001',
            'tanggal_faktur' => '2026-11-10',
            'grandtotal' => 7500000.00,
            'sudah_terbayar' => 7500000.00,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // Pembayaran 1: 2026-12-02 with total_bayar = 739,260 and potongan_admin = 2,500 (Nominal Bank = 736,760)
        $pembayaran1Id = DB::table('pembayaran_pembelian')->insertGetId([
            'supplier_id' => $supplierAId,
            'akun_bank_id' => $bankAId,
            'akun_hutang_id' => $hutangId,
            'akun_potongan_admin_id' => $potonganId,
            'nomer_pembayaran' => 'PB-1239',
            'tanggal' => '2026-12-02',
            'total_bayar' => 739260.00,
            'potongan_admin' => 2500.00,
            'keterangan' => 'PELUNASAN FAKTUR KIMIA FARMA NOV 2026',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('pembayaran_pembelian_rinci')->insert([
            'pembayaran_pembelian_id' => $pembayaran1Id,
            'faktur_pembelian_id' => $fakturA1,
            'nominal_bayar' => 739260.00,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // Pembayaran 2: 2026-12-09 without potongan_admin (0.00)
        $pembayaran2Id = DB::table('pembayaran_pembelian')->insertGetId([
            'supplier_id' => $supplierBId,
            'akun_bank_id' => $bankBId,
            'akun_hutang_id' => $hutangId,
            'akun_potongan_admin_id' => null,
            'nomer_pembayaran' => 'PB-1240',
            'tanggal' => '2026-12-09',
            'total_bayar' => 12500000.00,
            'potongan_admin' => 0.00,
            'keterangan' => 'PELUNASAN FAKTUR ENSEVAL NOV 2026',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('pembayaran_pembelian_rinci')->insert([
            [
                'pembayaran_pembelian_id' => $pembayaran2Id,
                'faktur_pembelian_id' => $fakturB2,
                'nominal_bayar' => 5000000.00,
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'pembayaran_pembelian_id' => $pembayaran2Id,
                'faktur_pembelian_id' => $fakturB1,
                'nominal_bayar' => 7500000.00,
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ]);

        return [
            'supplierAId' => $supplierAId,
            'supplierBId' => $supplierBId,
            'bankAId' => $bankAId,
            'bankBId' => $bankBId,
            'pembayaran1Id' => $pembayaran1Id,
            'pembayaran2Id' => $pembayaran2Id,
        ];
    }
}
