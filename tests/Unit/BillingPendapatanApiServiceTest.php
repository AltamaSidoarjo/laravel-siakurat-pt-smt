<?php

namespace Tests\Unit;

use App\Services\Bridging\BillingApiClient;
use App\Services\Bridging\BillingPendapatanApiService;
use Mockery;
use Tests\TestCase;

class BillingPendapatanApiServiceTest extends TestCase
{
    private BillingApiClient $apiClient;

    private BillingPendapatanApiService $service;

    protected function setUp(): void
    {
        parent::setUp();

        $this->apiClient = Mockery::mock(BillingApiClient::class);
        $this->service = new BillingPendapatanApiService($this->apiClient);
    }

    public function test_reference_options_for_kategori_jasa_and_jenis_pendapatan_are_sorted_and_filtered(): void
    {
        $this->apiClient->shouldReceive('getKategoriJasa')
            ->once()
            ->andReturn([
                ['id' => '2', 'nama' => 'BHP'],
                ['id' => '', 'nama' => 'Kosong'],
                ['id' => '1', 'nama' => ' APD '],
            ]);

        $this->apiClient->shouldReceive('getJenisPendapatan')
            ->once()
            ->andReturn([
                ['id' => 'BHP', 'nama' => 'BHP'],
                ['id' => 'ADM', 'nama' => ' Administrasi '],
            ]);

        $kategoriJasa = $this->service->getKategoriJasaOptions();
        $jenisPendapatan = $this->service->getJenisPendapatanOptions();

        $this->assertSame([
            ['id' => '1', 'nama' => 'APD'],
            ['id' => '2', 'nama' => 'BHP'],
        ], $kategoriJasa->all());

        $this->assertSame([
            ['id' => 'ADM', 'nama' => 'Administrasi'],
            ['id' => 'BHP', 'nama' => 'BHP'],
        ], $jenisPendapatan->all());
    }

    public function test_get_tagihan_kunjungan_normalizes_kunjungan_and_tagihan_items(): void
    {
        $this->apiClient->shouldReceive('getTagihan')
            ->once()
            ->with('3d4000fa-3ed0-4104-96ac-313096f006da')
            ->andReturn([
                'kunjungan' => [
                    'kunjunganId' => '3d4000fa-3ed0-4104-96ac-313096f006da',
                    'nomorReg' => '2608249JY0Z1',
                    'tanggal' => '2026-08-24T00:00:00',
                    'rm' => '0143186',
                    'nama' => 'IZWAR QUSHAYYI, AN',
                    'penjaminId' => 'umum',
                    'penjaminNama' => 'UMUM',
                    'unitId' => 'unit-igd',
                    'unitNama' => 'IGD',
                    'total' => 170396.63,
                ],
                'tagihan' => [
                    [
                        'nomor' => '466938471076238',
                        'jenisTransaksiId' => 'PJL',
                        'jenisTransaksiNama' => 'Penjualan',
                        'unitId' => 'unit-igd',
                        'unitNama' => 'IGD',
                        'penutupan' => 'SUDAH PENUTUPAN KASIR',
                        'createdAt' => '2026/08/24 02:38:58',
                        'jenisTagihan' => 'PASIEN',
                        'jumlah' => 40000,
                        'item' => [
                            [
                                'nama' => 'Karcis IGD',
                                'qty' => 1,
                                'harga' => 15000,
                                'jumlah' => 15000,
                                'dokterId' => null,
                                'dokterNama' => null,
                                'kelompokTagihanId' => '0102',
                                'kelompokTagihanNama' => 'Karcis',
                                'akunNomor' => '320203',
                                'akunNama' => 'Pendapatan lain-lain',
                            ],
                        ],
                    ],
                ],
            ]);

        $result = $this->service->getTagihanKunjungan('3d4000fa-3ed0-4104-96ac-313096f006da');

        $this->assertSame('2026-08-24', $result['kunjungan']['tanggal']);
        $this->assertSame('Umum', $result['kunjungan']['penjaminNama']);
        $this->assertSame(170396.63, $result['kunjungan']['total']);
        $this->assertSame('466938471076238', $result['tagihan'][0]['nomor']);
        $this->assertSame(15000.0, $result['tagihan'][0]['item'][0]['jumlah']);
        $this->assertNull($result['tagihan'][0]['item'][0]['dokterNama']);
    }
}
