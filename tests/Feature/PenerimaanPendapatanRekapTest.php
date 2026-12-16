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

class PenerimaanPendapatanRekapTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::disableForeignKeyConstraints();
        foreach ([
            'preferensi_perusahaan',
            'penerimaan_penjualan_rinci',
            'penerimaan_penjualan',
            'faktur_penjualan',
            'coa',
            'pelanggan',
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

        Schema::create('pelanggan', function (Blueprint $table) {
            $table->id();
            $table->boolean('status_aktif')->default(true);
            $table->string('kode_pelanggan')->nullable();
            $table->string('nama_pelanggan');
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

        Schema::create('faktur_penjualan', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('pelanggan_id')->nullable();
            $table->string('nomor_faktur');
            $table->date('tanggal_faktur')->nullable();
            $table->decimal('grandtotal', 15, 2)->default(0);
            $table->decimal('sudah_terbayar', 15, 2)->default(0);
            $table->string('nama_pasien')->nullable();
            $table->string('nomer_rekam_medis')->nullable();
            $table->string('status_proses')->nullable();
            $table->timestamps();
        });

        Schema::create('penerimaan_penjualan', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('pelanggan_id');
            $table->unsignedBigInteger('akun_bank_id');
            $table->unsignedBigInteger('akun_piutang_id');
            $table->unsignedBigInteger('akun_selisih_tarif_id')->nullable();
            $table->string('nomer');
            $table->date('tanggal');
            $table->decimal('jumlah_pembayaran', 15, 2)->default(0);
            $table->decimal('selisih_tarif', 15, 2)->default(0);
            $table->string('keterangan')->nullable();
            $table->string('created_by')->nullable();
            $table->string('updated_by')->nullable();
            $table->timestamps();
        });

        Schema::create('penerimaan_penjualan_rinci', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('penerimaan_penjualan_id');
            $table->unsignedBigInteger('faktur_penjualan_id');
            $table->decimal('nominal_bayar', 15, 2)->default(0);
            $table->timestamps();
        });
    }

    protected function tearDown(): void
    {
        Schema::disableForeignKeyConstraints();
        foreach ([
            'preferensi_perusahaan',
            'penerimaan_penjualan_rinci',
            'penerimaan_penjualan',
            'faktur_penjualan',
            'coa',
            'pelanggan',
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
            ->get(route('pendapatan.penerimaan.rekap'))
            ->assertForbidden();

        $this->actingAs($unauthorizedUser)
            ->getJson(route('pendapatan.penerimaan.rekap.rincian', $dataset['penerimaan1Id']))
            ->assertForbidden();

        $this->actingAs($unauthorizedUser)
            ->getJson(route('pendapatan.penerimaan.rekap.rincian-bulk'))
            ->assertForbidden();

        $this->actingAs($unauthorizedUser)
            ->get(route('pendapatan.penerimaan.rekap.export-excel', [
                'startDate' => '2026-12-01',
                'endDate' => '2026-12-31',
            ]))
            ->assertForbidden();
    }

    public function test_index_supports_penjamin_and_akun_bank_filters_and_links_to_rekap(): void
    {
        $dataset = $this->seedDataset();
        $user = $this->createUserWithPermissions([
            'pendapatan.penerimaan' => ['view' => true, 'update' => true],
        ]);

        $indexResponse = $this->actingAs($user)
            ->get(route('pendapatan.penerimaan.index', [
                'startDate' => '2026-12-01',
                'endDate' => '2026-12-31',
                'pelangganIds' => [$dataset['pelangganBId']],
                'akunBankIds' => [$dataset['bankBId']],
            ]));

        $indexResponse->assertOk();
        $indexResponse->assertSee('Rekap Penerimaan');
        $indexResponse->assertSee('pelangganIds[]', false);
        $indexResponse->assertSee('akunBankIds[]', false);

        $dataTableResponse = $this->actingAs($user)
            ->getJson(route('pendapatan.penerimaan.load-data', [
                'startDate' => '2026-12-01',
                'endDate' => '2026-12-31',
                'pelangganIds' => [$dataset['pelangganBId']],
                'akunBankIds' => [$dataset['bankBId']],
                'search' => ['value' => '', 'regex' => 'false'],
            ]));

        $dataTableResponse->assertOk();
        $rows = $dataTableResponse->json('data');
        $this->assertCount(1, $rows);
        $this->assertSame('JU0371226 A', $rows[0]['nomer']);

        $csvResponse = $this->actingAs($user)
            ->get(route('pendapatan.penerimaan.export-csv', [
                'startDate' => '2026-12-01',
                'endDate' => '2026-12-31',
                'pelangganIds' => [$dataset['pelangganBId']],
                'akunBankIds' => [$dataset['bankBId']],
            ]));

        $csvResponse->assertOk();
        $csvContent = $csvResponse->streamedContent();
        $this->assertStringContainsString('JU0371226 A', $csvContent);
        $this->assertStringNotContainsString('JU0511226', $csvContent);
    }

    public function test_rekap_page_renders_filtered_rows_and_permission_aware_links(): void
    {
        $dataset = $this->seedDataset();

        $editorUser = $this->createUserWithPermissions([
            'pendapatan.penerimaan' => ['view' => true, 'update' => true],
            'pendapatan.invoice' => ['view' => true],
        ]);

        $response = $this->actingAs($editorUser)
            ->get(route('pendapatan.penerimaan.rekap', [
                'startDate' => '2026-12-01',
                'endDate' => '2026-12-31',
            ]));

        $response->assertOk();
        $response->assertSeeInOrder(['JU0371226 A', 'JU0511226']);
        $response->assertSee('56.488.111,00');
        $response->assertSee('2.088.549,00');
        $response->assertDontSee('Grand Total');
        $response->assertSee(route('pendapatan.penerimaan.edit', $dataset['penerimaan1Id']), false);

        // View-only user without update permission should NOT get edit links
        $viewerUser = $this->createUserWithPermissions([
            'pendapatan.penerimaan' => ['view' => true, 'update' => false],
        ]);

        $viewerResponse = $this->actingAs($viewerUser)
            ->get(route('pendapatan.penerimaan.rekap', [
                'startDate' => '2026-12-01',
                'endDate' => '2026-12-31',
            ]));

        $viewerResponse->assertOk();
        $viewerResponse->assertSee('JU0511226');
        $viewerResponse->assertDontSee(route('pendapatan.penerimaan.edit', $dataset['penerimaan1Id']), false);
    }

    public function test_rekap_search_matches_detail_fields_and_sets_auto_expand_ids(): void
    {
        $dataset = $this->seedDataset();
        $user = $this->createUserWithPermissions([
            'pendapatan.penerimaan' => ['view' => true],
        ]);

        // Search by nama pasien
        $responsePasien = $this->actingAs($user)
            ->get(route('pendapatan.penerimaan.rekap', [
                'startDate' => '2026-12-01',
                'endDate' => '2026-12-31',
                'search' => 'SITI JUBAIDAH',
            ]));

        $responsePasien->assertOk();
        $responsePasien->assertSee('JU0371226 A');
        $responsePasien->assertDontSee('JU0511226');
        $responsePasien->assertViewHas('autoExpandIds', [$dataset['penerimaan2Id']]);

        // Search by nomor RM (with leading zero)
        $responseRm = $this->actingAs($user)
            ->get(route('pendapatan.penerimaan.rekap', [
                'startDate' => '2026-12-01',
                'endDate' => '2026-12-31',
                'search' => '0020261221',
            ]));

        $responseRm->assertOk();
        $responseRm->assertSee('JU0371226 A');
        $responseRm->assertDontSee('JU0511226');
        $responseRm->assertViewHas('autoExpandIds', [$dataset['penerimaan2Id']]);

        // Search by nomor faktur
        $responseFaktur = $this->actingAs($user)
            ->get(route('pendapatan.penerimaan.rekap', [
                'startDate' => '2026-12-01',
                'endDate' => '2026-12-31',
                'search' => '2026/11/10/000164',
            ]));

        $responseFaktur->assertOk();
        $responseFaktur->assertSee('JU0371226 A');
        $responseFaktur->assertDontSee('JU0511226');
        $responseFaktur->assertViewHas('autoExpandIds', [$dataset['penerimaan2Id']]);
    }

    public function test_rekap_rincian_and_bulk_return_sorted_details_and_conditional_selisih_tarif(): void
    {
        $dataset = $this->seedDataset();

        $userWithInvoice = $this->createUserWithPermissions([
            'pendapatan.penerimaan' => ['view' => true],
            'pendapatan.invoice' => ['view' => true],
        ]);

        // Penerimaan 2 has selisih_tarif = 0 and 2 fakturs inserted out-of-order
        $responseNoSelisih = $this->actingAs($userWithInvoice)
            ->getJson(route('pendapatan.penerimaan.rekap.rincian', $dataset['penerimaan2Id']));

        $responseNoSelisih->assertOk()
            ->assertJsonPath('data.has_selisih_tarif', false)
            ->assertJsonPath('data.total_display', '56.488.111,00')
            ->assertJsonPath('data.items.0.nomor_faktur', '2026/11/10/000164')
            ->assertJsonPath('data.items.0.tanggal_faktur', '2026-11-10')
            ->assertJsonPath('data.items.1.nomor_faktur', '2026/11/22/000017')
            ->assertJsonPath('data.items.1.tanggal_faktur', '2026-11-24');

        $this->assertNotNull($responseNoSelisih->json('data.items.0.faktur_link'));

        // Penerimaan 1 has selisih_tarif = 250000.00
        $responseWithSelisih = $this->actingAs($userWithInvoice)
            ->getJson(route('pendapatan.penerimaan.rekap.rincian', $dataset['penerimaan1Id']));

        $responseWithSelisih->assertOk()
            ->assertJsonPath('data.has_selisih_tarif', true)
            ->assertJsonPath('data.selisih_tarif_display', '250.000,00')
            ->assertJsonPath('data.akun_selisih_tarif_display', '419.01 - Selisih Tarif Klaim')
            ->assertJsonPath('data.total_display', '2.088.549,00');

        // User without invoice view gets null faktur_link
        $userWithoutInvoice = $this->createUserWithPermissions([
            'pendapatan.penerimaan' => ['view' => true],
            'pendapatan.invoice' => ['view' => false],
        ]);

        $this->actingAs($userWithoutInvoice)
            ->getJson(route('pendapatan.penerimaan.rekap.rincian', $dataset['penerimaan2Id']))
            ->assertOk()
            ->assertJsonPath('data.items.0.faktur_link', null);

        // Bulk endpoint returns map keyed by penerimaan ID
        $bulkResponse = $this->actingAs($userWithInvoice)
            ->getJson(route('pendapatan.penerimaan.rekap.rincian-bulk', [
                'startDate' => '2026-12-01',
                'endDate' => '2026-12-31',
            ]));

        $bulkResponse->assertOk();
        $bulkData = $bulkResponse->json('data');
        $this->assertArrayHasKey((string) $dataset['penerimaan1Id'], $bulkData);
        $this->assertArrayHasKey((string) $dataset['penerimaan2Id'], $bulkData);
    }

    public function test_export_excel_builds_expanded_grouped_sheet_without_grand_total_and_ignores_search(): void
    {
        $dataset = $this->seedDataset();
        $user = $this->createUserWithPermissions([
            'pendapatan.penerimaan' => ['view' => true],
        ]);

        // Even if search parameter is supplied, export must ignore it and export all rows matching date/penjamin/bank
        $response = $this->actingAs($user)
            ->get(route('pendapatan.penerimaan.rekap.export-excel', [
                'startDate' => '2026-12-01',
                'endDate' => '2026-12-31',
                'search' => 'SITI JUBAIDAH',
            ]));

        $response->assertOk();
        $this->assertStringContainsString(
            'rekap-penerimaan-pendapatan-20261201-20261231.xlsx',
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
        $this->assertSame('Penjamin', $sheet->getCell('C1')->getValue());
        $this->assertSame('Akun Bank', $sheet->getCell('D1')->getValue());
        $this->assertSame('Jumlah Pembayaran', $sheet->getCell('E1')->getValue());
        $this->assertSame('Keterangan', $sheet->getCell('F1')->getValue());

        // Row 2: Penerimaan 2 (2026-12-09, DESC order), selisih_tarif = 0
        $this->assertSame('JU0371226 A', $sheet->getCell('A2')->getValue());
        $this->assertSame(56488111.0, (float) $sheet->getCell('E2')->getValue());
        $this->assertSame(0, $sheet->getRowDimension(2)->getOutlineLevel());

        // Row 3: Sub-header (outline level 1, visible = true -> default expanded)
        $this->assertSame('No. Faktur', $sheet->getCell('A3')->getValue());
        $this->assertSame(1, $sheet->getRowDimension(3)->getOutlineLevel());
        $this->assertTrue($sheet->getRowDimension(3)->getVisible());

        // Row 4-5: Detail faktur (sorted tanggal_faktur ASC), No. RM leading zero preserved as string
        $this->assertSame('2026/11/10/000164', $sheet->getCell('A4')->getValue());
        $this->assertSame('0020261221', $sheet->getCell('C4')->getValue());
        $this->assertSame('MISMAN, TN', $sheet->getCell('D4')->getValue());
        $this->assertSame(41023370.0, (float) $sheet->getCell('E4')->getValue());
        $this->assertSame(1, $sheet->getRowDimension(4)->getOutlineLevel());
        $this->assertTrue($sheet->getRowDimension(4)->getVisible());

        $this->assertSame('2026/11/22/000017', $sheet->getCell('A5')->getValue());
        $this->assertSame('SITI JUBAIDAH, NY', $sheet->getCell('D5')->getValue());
        $this->assertSame(15464741.0, (float) $sheet->getCell('E5')->getValue());

        // Row 6: Total for Penerimaan 2 (no Selisih Tarif row since selisih_tarif = 0)
        $this->assertSame('Total', $sheet->getCell('D6')->getValue());
        $this->assertSame('=SUM(E4:E5)', $sheet->getCell('E6')->getValue());
        $this->assertSame(56488111.0, (float) $sheet->getCell('E6')->getCalculatedValue());
        $this->assertSame(1, $sheet->getRowDimension(6)->getOutlineLevel());
        $this->assertTrue($sheet->getRowDimension(6)->getVisible());

        // Row 7: Penerimaan 1 (2026-12-02) included because search is ignored; has Selisih Tarif
        $this->assertSame('JU0511226', $sheet->getCell('A7')->getValue());
        $this->assertSame(2088549.0, (float) $sheet->getCell('E7')->getValue());
        $this->assertSame(0, $sheet->getRowDimension(7)->getOutlineLevel());

        // Row 8: Sub-header, Row 9: Faktur, Row 10: Selisih Tarif, Row 11: Total
        $this->assertSame('No. Faktur', $sheet->getCell('A8')->getValue());
        $this->assertSame('2026/11/01/000001', $sheet->getCell('A9')->getValue());
        $this->assertSame(1838549.0, (float) $sheet->getCell('E9')->getValue());
        $this->assertSame('Selisih Tarif (419.01 - Selisih Tarif Klaim)', $sheet->getCell('D10')->getValue());
        $this->assertSame(250000.0, (float) $sheet->getCell('E10')->getValue());
        $this->assertSame(1, $sheet->getRowDimension(10)->getOutlineLevel());
        $this->assertTrue($sheet->getRowDimension(10)->getVisible());

        $this->assertSame('Total', $sheet->getCell('D11')->getValue());
        $this->assertSame('=SUM(E9:E10)', $sheet->getCell('E11')->getValue());
        $this->assertSame(2088549.0, (float) $sheet->getCell('E11')->getCalculatedValue());
        $this->assertSame(11, $sheet->getHighestRow());

        $spreadsheet->disconnectWorksheets();

        // Verify Excel export DOES respect pelangganIds filter
        $filteredResponse = $this->actingAs($user)
            ->get(route('pendapatan.penerimaan.rekap.export-excel', [
                'startDate' => '2026-12-01',
                'endDate' => '2026-12-31',
                'pelangganIds' => [$dataset['pelangganAId']],
            ]));

        $filteredResponse->assertOk();
        $filteredSpreadsheet = IOFactory::load($filteredResponse->getFile()->getPathname());
        $filteredSheet = $filteredSpreadsheet->getActiveSheet();

        $this->assertSame('JU0511226', $filteredSheet->getCell('A2')->getValue());
        $this->assertSame('Total', $filteredSheet->getCell('D6')->getValue());
        $this->assertSame(2088549.0, (float) $filteredSheet->getCell('E6')->getCalculatedValue());
        $this->assertSame('#,##0.00_);(#,##0.00);0.00_)', $filteredSheet->getStyle('E5')->getNumberFormat()->getFormatCode());
        $this->assertSame(6, $filteredSheet->getHighestRow());
        $filteredSpreadsheet->disconnectWorksheets();
    }

    public function test_negative_selisih_tarif_is_formatted_in_accounting_parentheses(): void
    {
        $dataset = $this->seedDataset();

        DB::table('penerimaan_penjualan')
            ->where('id', $dataset['penerimaan1Id'])
            ->update([
                'selisih_tarif' => -250000.00,
                'jumlah_pembayaran' => 1588549.00,
            ]);

        $user = $this->createUserWithPermissions([
            'pendapatan.penerimaan' => ['view' => true],
        ]);

        $this->actingAs($user)
            ->getJson(route('pendapatan.penerimaan.rekap.rincian', $dataset['penerimaan1Id']))
            ->assertOk()
            ->assertJsonPath('data.has_selisih_tarif', true)
            ->assertJsonPath('data.selisih_tarif', -250000)
            ->assertJsonPath('data.selisih_tarif_display', '(250.000,00)')
            ->assertJsonPath('data.total_display', '1.588.549,00');

        $excelResponse = $this->actingAs($user)
            ->get(route('pendapatan.penerimaan.rekap.export-excel', [
                'startDate' => '2026-12-01',
                'endDate' => '2026-12-31',
                'pelangganIds' => [$dataset['pelangganAId']],
            ]));

        $excelResponse->assertOk();
        $spreadsheet = IOFactory::load($excelResponse->getFile()->getPathname());
        $sheet = $spreadsheet->getActiveSheet();

        $this->assertSame(-250000.0, (float) $sheet->getCell('E5')->getValue());
        $this->assertSame('#,##0.00_);(#,##0.00);0.00_)', $sheet->getStyle('E5')->getNumberFormat()->getFormatCode());
        $this->assertSame('=SUM(E4:E5)', $sheet->getCell('E6')->getValue());
        $this->assertSame(1588549.0, (float) $sheet->getCell('E6')->getCalculatedValue());
        $spreadsheet->disconnectWorksheets();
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
                    'group_nama' => 'Pendapatan',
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
        $pelangganAId = DB::table('pelanggan')->insertGetId([
            'status_aktif' => true,
            'kode_pelanggan' => 'A24',
            'nama_pelanggan' => 'AdMedika',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $pelangganBId = DB::table('pelanggan')->insertGetId([
            'status_aktif' => true,
            'kode_pelanggan' => 'A04',
            'nama_pelanggan' => 'Jasa Raharja',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $bankAId = DB::table('coa')->insertGetId([
            'status_aktif' => true,
            'kode' => '112.05.03',
            'nama' => 'Admedika',
            'is_postable' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $bankBId = DB::table('coa')->insertGetId([
            'status_aktif' => true,
            'kode' => '112.05.09',
            'nama' => 'Jasa Raharja',
            'is_postable' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $piutangId = DB::table('coa')->insertGetId([
            'status_aktif' => true,
            'kode' => '113.01',
            'nama' => 'Piutang Usaha',
            'is_postable' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $selisihId = DB::table('coa')->insertGetId([
            'status_aktif' => true,
            'kode' => '419.01',
            'nama' => 'Selisih Tarif Klaim',
            'is_postable' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $fakturA1 = DB::table('faktur_penjualan')->insertGetId([
            'pelanggan_id' => $pelangganAId,
            'nomor_faktur' => '2026/11/01/000001',
            'tanggal_faktur' => '2026-11-01',
            'grandtotal' => 1838549.00,
            'sudah_terbayar' => 1838549.00,
            'nama_pasien' => 'BUDI, TN',
            'nomer_rekam_medis' => '2026000001',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // Insert later faktur first to verify ASC sorting by tanggal_faktur
        $fakturB2 = DB::table('faktur_penjualan')->insertGetId([
            'pelanggan_id' => $pelangganBId,
            'nomor_faktur' => '2026/11/22/000017',
            'tanggal_faktur' => '2026-11-24',
            'grandtotal' => 15464741.00,
            'sudah_terbayar' => 15464741.00,
            'nama_pasien' => 'SITI JUBAIDAH, NY',
            'nomer_rekam_medis' => '2019051332',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $fakturB1 = DB::table('faktur_penjualan')->insertGetId([
            'pelanggan_id' => $pelangganBId,
            'nomor_faktur' => '2026/11/10/000164',
            'tanggal_faktur' => '2026-11-10',
            'grandtotal' => 41023370.00,
            'sudah_terbayar' => 41023370.00,
            'nama_pasien' => 'MISMAN, TN',
            'nomer_rekam_medis' => '0020261221',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // Penerimaan 1: 2026-12-02 with selisih_tarif = 250,000
        $penerimaan1Id = DB::table('penerimaan_penjualan')->insertGetId([
            'pelanggan_id' => $pelangganAId,
            'akun_bank_id' => $bankAId,
            'akun_piutang_id' => $piutangId,
            'akun_selisih_tarif_id' => $selisihId,
            'nomer' => 'JU0511226',
            'tanggal' => '2026-12-02',
            'jumlah_pembayaran' => 2088549.00,
            'selisih_tarif' => 250000.00,
            'keterangan' => 'PENGAJUAN PIUTANG ADMEDIKA BULAN NOV 2026',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('penerimaan_penjualan_rinci')->insert([
            'penerimaan_penjualan_id' => $penerimaan1Id,
            'faktur_penjualan_id' => $fakturA1,
            'nominal_bayar' => 1838549.00,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // Penerimaan 2: 2026-12-09 without selisih_tarif (0.00)
        $penerimaan2Id = DB::table('penerimaan_penjualan')->insertGetId([
            'pelanggan_id' => $pelangganBId,
            'akun_bank_id' => $bankBId,
            'akun_piutang_id' => $piutangId,
            'akun_selisih_tarif_id' => null,
            'nomer' => 'JU0371226 A',
            'tanggal' => '2026-12-09',
            'jumlah_pembayaran' => 56488111.00,
            'selisih_tarif' => 0.00,
            'keterangan' => 'PENGAJUAN PIUTANG JASA RAHARJA BLN NOV 2026',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('penerimaan_penjualan_rinci')->insert([
            [
                'penerimaan_penjualan_id' => $penerimaan2Id,
                'faktur_penjualan_id' => $fakturB2,
                'nominal_bayar' => 15464741.00,
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'penerimaan_penjualan_id' => $penerimaan2Id,
                'faktur_penjualan_id' => $fakturB1,
                'nominal_bayar' => 41023370.00,
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ]);

        return [
            'pelangganAId' => $pelangganAId,
            'pelangganBId' => $pelangganBId,
            'bankAId' => $bankAId,
            'bankBId' => $bankBId,
            'penerimaan1Id' => $penerimaan1Id,
            'penerimaan2Id' => $penerimaan2Id,
        ];
    }
}
