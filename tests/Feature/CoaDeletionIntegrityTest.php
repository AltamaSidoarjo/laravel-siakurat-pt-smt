<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsureModuleAccess;
use App\Models\Coa;
use App\Models\User;
use App\Services\Bukubesar\CoaService;
use DomainException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class CoaDeletionIntegrityTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::disableForeignKeyConstraints();
        Schema::dropIfExists('preferensi_perusahaan');
        Schema::dropIfExists('setting_arus_kas_pengecualian');
        Schema::dropIfExists('setting_arus_kas_coa');
        Schema::dropIfExists('indikator_kinerja_mapping_coa');
        Schema::dropIfExists('mapping_pendapatan_kamar');
        Schema::dropIfExists('mapping_pendapatan');
        Schema::dropIfExists('tipe_coa');
        Schema::dropIfExists('bukubesar');
        Schema::dropIfExists('jurnal_umum_rinci');
        Schema::dropIfExists('coa');
        Schema::dropIfExists('log_aktifitas');
        Schema::dropIfExists('users');
        Schema::enableForeignKeyConstraints();

        Schema::create('log_aktifitas', function (Blueprint $table) {
            $table->increments('id');
            $table->string('nama_user');
            $table->string('modul');
            $table->string('tipe');
            $table->text('payload')->nullable();
            $table->timestamps();
        });

        Schema::create('users', function (Blueprint $table) {
            $table->increments('id');
            $table->string('name');
            $table->string('email')->unique();
            $table->string('password');
            $table->rememberToken();
            $table->timestamps();
        });

        Schema::create('coa', function (Blueprint $table) {
            $table->increments('id');
            $table->integer('status_aktif')->default(1);
            $table->unsignedInteger('parent_coa')->nullable();
            $table->string('tipe_coa')->nullable();
            $table->string('arus_kas_aktivitas')->nullable();
            $table->string('arus_kas_kelompok')->nullable();
            $table->string('kode');
            $table->string('nama');
            $table->string('deskripsi')->nullable();
            $table->boolean('is_postable')->default(true);
            $table->timestamps();
        });

        Schema::create('bukubesar', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('coa_id');
            $table->unsignedInteger('sumber_id')->nullable();
            $table->date('tanggal');
            $table->string('nomer');
            $table->text('keterangan')->nullable();
            $table->decimal('nominal', 15, 2)->default(0);
            $table->string('tipe_mutasi', 1);
            $table->string('sumber_transaksi');
            $table->unsignedSmallInteger('periode_tahun');
            $table->unsignedTinyInteger('periode_bulan');
            $table->timestamps();
        });

        Schema::create('jurnal_umum_rinci', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('jurnal_umum_id');
            $table->unsignedInteger('coa_id');
            $table->decimal('debit', 15, 2)->default(0);
            $table->decimal('kredit', 15, 2)->default(0);
            $table->text('catatan')->nullable();
            $table->timestamps();
        });

        Schema::create('tipe_coa', function (Blueprint $table) {
            $table->increments('id');
            $table->string('nama');
            $table->integer('status_aktif')->default(1);
            $table->timestamps();
        });

        Schema::create('mapping_pendapatan', function (Blueprint $table) {
            $table->increments('mapping_pendapatan_id');
            $table->string('kode_jenis_perawatan');
            $table->string('kode_penjamin')->default('UMUM');
            $table->unsignedInteger('coa_id');
            $table->string('sumber_tindakan')->default('ralan');
            $table->timestamps();
        });

        Schema::create('mapping_pendapatan_kamar', function (Blueprint $table) {
            $table->increments('mapping_pendapatan_kamar_id');
            $table->string('kode_kamar');
            $table->string('nama_kamar')->nullable();
            $table->string('status_aktif', 1)->default('1');
            $table->unsignedInteger('pendapatan_kamar_coa_id');
        });

        Schema::create('indikator_kinerja_mapping_coa', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('indikator_id');
            $table->unsignedInteger('coa_id');
            $table->string('peran', 30)->default('numerator');
            $table->boolean('is_excluded')->default(false);
            $table->timestamps();
        });

        Schema::create('setting_arus_kas_coa', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('setting_arus_kas_id');
            $table->unsignedInteger('coa_id');
            $table->timestamps();
        });

        Schema::create('setting_arus_kas_pengecualian', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('coa_id');
            $table->string('alasan')->nullable();
            $table->timestamps();
        });

        Schema::create('preferensi_perusahaan', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('coa_id')->nullable();
            $table->string('nama_perusahaan')->nullable();
            $table->timestamps();
        });
    }

    public function test_it_rejects_deletion_of_parent_coa_with_children(): void
    {
        $parentId = DB::table('coa')->insertGetId([
            'kode' => '100000',
            'nama' => 'Aset Lancar Induk',
            'status_aktif' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('coa')->insert([
            'kode' => '100001',
            'nama' => 'Kas Anak',
            'parent_coa' => $parentId,
            'status_aktif' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $parent = Coa::query()->find($parentId);

        $response = $this
            ->withoutMiddleware(EnsureModuleAccess::class)
            ->actingAs($this->makeUser())
            ->delete(route('bukubesar.coa.destroy', $parent));

        $response
            ->assertRedirect(route('bukubesar.coa.edit', $parent))
            ->assertSessionHas('error');

        $this->assertDatabaseHas('coa', ['id' => $parentId]);
    }

    public function test_it_rejects_deletion_of_coa_having_bukubesar_transactions(): void
    {
        $coaId = DB::table('coa')->insertGetId([
            'kode' => '111001',
            'nama' => 'Kas Operasional',
            'status_aktif' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('bukubesar')->insert([
            'coa_id' => $coaId,
            'sumber_id' => 1,
            'tanggal' => '2026-05-20',
            'nomer' => 'JU-001',
            'keterangan' => 'Kas masuk',
            'nominal' => 500_000,
            'tipe_mutasi' => 'D',
            'sumber_transaksi' => 'Jurnal Umum',
            'periode_tahun' => 2026,
            'periode_bulan' => 5,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $coa = Coa::query()->find($coaId);

        $response = $this
            ->withoutMiddleware(EnsureModuleAccess::class)
            ->actingAs($this->makeUser())
            ->delete(route('bukubesar.coa.destroy', $coa));

        $response
            ->assertRedirect(route('bukubesar.coa.edit', $coa))
            ->assertSessionHas('error');

        $this->assertDatabaseHas('coa', ['id' => $coaId]);
    }

    public function test_it_rejects_deletion_of_coa_referenced_in_system_mapping(): void
    {
        $this->assertDeletionRejectedForConfiguration('410001', 'Pendapatan Tindakan Rawat Jalan', function (int $coaId): void {
            DB::table('mapping_pendapatan')->insert([
                'kode_jenis_perawatan' => 'T001',
                'kode_penjamin' => 'UMUM',
                'coa_id' => $coaId,
                'sumber_tindakan' => 'ralan',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        });
    }

    public function test_it_rejects_deletion_of_coa_referenced_in_mapping_pendapatan_kamar(): void
    {
        $this->assertDeletionRejectedForConfiguration('402.01.11', 'Pendapatan Kamar Rawat Inap', function (int $coaId): void {
            DB::table('mapping_pendapatan_kamar')->insert([
                'kode_kamar' => 'KMR-01',
                'nama_kamar' => 'Kamar VIP',
                'status_aktif' => '1',
                'pendapatan_kamar_coa_id' => $coaId,
            ]);
        });
    }

    public function test_it_rejects_deletion_of_coa_referenced_in_indikator_kinerja_mapping_coa(): void
    {
        $this->assertDeletionRejectedForConfiguration('410002', 'Pendapatan Layanan KPI', function (int $coaId): void {
            DB::table('indikator_kinerja_mapping_coa')->insert([
                'indikator_id' => 1,
                'coa_id' => $coaId,
                'peran' => 'numerator',
                'is_excluded' => false,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        });
    }

    public function test_it_rejects_deletion_of_coa_referenced_in_setting_arus_kas_coa(): void
    {
        $this->assertDeletionRejectedForConfiguration('410003', 'Pendapatan Arus Kas', function (int $coaId): void {
            DB::table('setting_arus_kas_coa')->insert([
                'setting_arus_kas_id' => 1,
                'coa_id' => $coaId,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        });
    }

    public function test_it_rejects_deletion_of_coa_referenced_in_setting_arus_kas_pengecualian(): void
    {
        $this->assertDeletionRejectedForConfiguration('410004', 'Akun Pengecualian Arus Kas', function (int $coaId): void {
            DB::table('setting_arus_kas_pengecualian')->insert([
                'coa_id' => $coaId,
                'alasan' => 'Non-kas',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        });
    }

    public function test_it_rejects_deletion_of_coa_referenced_in_preferensi_perusahaan(): void
    {
        $this->assertDeletionRejectedForConfiguration('310001', 'Akun Preferensi Perusahaan', function (int $coaId): void {
            DB::table('preferensi_perusahaan')->insert([
                'coa_id' => $coaId,
                'nama_perusahaan' => 'RS Uji',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        });
    }

    public function test_it_renders_edit_page_when_configuration_mapping_tables_exist(): void
    {
        $coaId = DB::table('coa')->insertGetId([
            'kode' => '410005',
            'nama' => 'Pendapatan Uji Edit',
            'status_aktif' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $coa = Coa::query()->find($coaId);

        $response = $this
            ->withoutMiddleware(EnsureModuleAccess::class)
            ->actingAs($this->makeUser())
            ->get(route('bukubesar.coa.edit', $coa));

        $response->assertOk();
    }

    public function test_controller_destroy_redirects_with_error_when_foreign_key_constraint_fails(): void
    {
        Schema::enableForeignKeyConstraints();
        Schema::dropIfExists('temp_coa_fk_guard');
        Schema::create('temp_coa_fk_guard', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('coa_id');
            $table->foreign('coa_id')->references('id')->on('coa')->restrictOnDelete();
        });

        try {
            $coaId = DB::table('coa')->insertGetId([
                'kode' => '410006',
                'nama' => 'Akun Dilindungi FK',
                'status_aktif' => 1,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            DB::table('temp_coa_fk_guard')->insert(['coa_id' => $coaId]);

            $coa = Coa::query()->find($coaId);

            $response = $this
                ->withoutMiddleware(EnsureModuleAccess::class)
                ->actingAs($this->makeUser())
                ->delete(route('bukubesar.coa.destroy', $coa));

            $response
                ->assertRedirect(route('bukubesar.coa.edit', $coa))
                ->assertSessionHas('error');

            $this->assertDatabaseHas('coa', ['id' => $coaId]);
        } finally {
            Schema::dropIfExists('temp_coa_fk_guard');
        }
    }

    public function test_it_successfully_deletes_clean_leaf_coa(): void
    {
        $coaId = DB::table('coa')->insertGetId([
            'kode' => '999999',
            'nama' => 'Akun Sementara Tanpa Transaksi',
            'status_aktif' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $coa = Coa::query()->find($coaId);

        $response = $this
            ->withoutMiddleware(EnsureModuleAccess::class)
            ->actingAs($this->makeUser())
            ->delete(route('bukubesar.coa.destroy', $coa));

        $response
            ->assertRedirect(route('bukubesar.coa.index'))
            ->assertSessionHas('success');

        $this->assertDatabaseMissing('coa', ['id' => $coaId]);
    }

    public function test_service_delete_throws_domain_exception_when_integrity_check_fails(): void
    {
        $coaId = DB::table('coa')->insertGetId([
            'kode' => '111002',
            'nama' => 'Kas Service Integrity Test',
            'status_aktif' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('bukubesar')->insert([
            'coa_id' => $coaId,
            'sumber_id' => 1,
            'tanggal' => '2026-05-20',
            'nomer' => 'JU-002',
            'keterangan' => 'Kas masuk',
            'nominal' => 250_000,
            'tipe_mutasi' => 'D',
            'sumber_transaksi' => 'Jurnal Umum',
            'periode_tahun' => 2026,
            'periode_bulan' => 5,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $coa = Coa::query()->find($coaId);
        $service = app(CoaService::class);

        $this->expectException(DomainException::class);

        $service->delete($coa);
    }

    private function assertDeletionRejectedForConfiguration(string $kode, string $nama, callable $seedReference): void
    {
        $coaId = DB::table('coa')->insertGetId([
            'kode' => $kode,
            'nama' => $nama,
            'status_aktif' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $seedReference($coaId);

        $coa = Coa::query()->find($coaId);

        $response = $this
            ->withoutMiddleware(EnsureModuleAccess::class)
            ->actingAs($this->makeUser())
            ->delete(route('bukubesar.coa.destroy', $coa));

        $response
            ->assertRedirect(route('bukubesar.coa.edit', $coa))
            ->assertSessionHas('error');

        $this->assertDatabaseHas('coa', ['id' => $coaId]);
    }

    private function makeUser(): User
    {
        return User::factory()->make([
            'id' => 1,
            'name' => 'Admin Akuntansi',
            'email' => 'admin@example.com',
        ]);
    }
}
