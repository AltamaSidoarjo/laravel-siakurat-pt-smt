<?php

namespace App\Services\Bridging;

use App\Models\SimrsImportPendapatan;
use Illuminate\Support\Collection;

class BillingPendapatanApiService
{
    public const RAWAT_JALAN = 'rawat_jalan';

    public const IGD = 'igd';

    public const RAWAT_INAP = 'rawat_inap';

    public function __construct(
        private readonly BillingApiClient $billingApiClient,
    ) {}

    public function getDokterOptions(): Collection
    {
        return $this->normalizeReferensiOptions($this->billingApiClient->getDokter());
    }

    public function getPoliOptions(): Collection
    {
        return $this->normalizeReferensiOptions($this->billingApiClient->getPoli());
    }

    public function getKategoriJasaOptions(): Collection
    {
        return $this->normalizeReferensiOptions($this->billingApiClient->getKategoriJasa());
    }

    public function getJenisPendapatanOptions(): Collection
    {
        return $this->normalizeReferensiOptions($this->billingApiClient->getJenisPendapatan());
    }

    /** @deprecated Use getPoliOptions(). */
    public function getSpesialisOptions(): Collection
    {
        return $this->getPoliOptions();
    }

    public function getPenjaminOptions(): Collection
    {
        return collect($this->billingApiClient->getPenjamin())
            ->filter(fn (mixed $row) => is_array($row)
                && filled($row['id'] ?? null)
                && filled($row['nama'] ?? null))
            ->map(function (array $row): array {
                $name = trim((string) $row['nama']);

                return [
                    'id' => (string) $row['id'],
                    'nama' => strcasecmp($name, 'UMUM') === 0 ? 'Umum' : $name,
                ];
            })
            ->unique(fn (array $row) => mb_strtolower($row['nama']))
            ->sortBy('nama', SORT_NATURAL | SORT_FLAG_CASE)
            ->values();
    }

    public function getRincianAkun(string $externalId): Collection
    {
        return collect($this->billingApiClient->getAkun($externalId))
            ->filter(fn (mixed $row) => is_array($row))
            ->map(function (array $row): array {
                $biaya = is_numeric($row['biaya'] ?? null) ? (float) $row['biaya'] : null;
                $jumlah = is_numeric($row['jml'] ?? null) ? (float) $row['jml'] : null;

                return [
                    'akun' => trim((string) ($row['akun'] ?? '')),
                    'biaya' => $biaya,
                    'jumlah' => $jumlah,
                    'job' => filled($row['job'] ?? null) ? (string) $row['job'] : null,
                    'subtotal' => $biaya !== null && $jumlah !== null
                        ? round($biaya * $jumlah, 2)
                        : null,
                ];
            })
            ->values();
    }

    public function getTagihanKunjungan(string $kunjunganId): array
    {
        $payload = $this->billingApiClient->getTagihan($kunjunganId);
        $kunjunganRaw = is_array($payload['kunjungan'] ?? null) ? $payload['kunjungan'] : [];
        $tagihanRaw = is_array($payload['tagihan'] ?? null) ? $payload['tagihan'] : [];

        $tagihan = collect($tagihanRaw)
            ->filter(fn (mixed $row): bool => is_array($row))
            ->map(function (array $row): array {
                $items = collect(is_array($row['item'] ?? null) ? $row['item'] : [])
                    ->filter(fn (mixed $item): bool => is_array($item))
                    ->map(fn (array $item): array => [
                        'nama' => trim((string) ($item['nama'] ?? '')),
                        'qty' => is_numeric($item['qty'] ?? null) ? (float) $item['qty'] : null,
                        'harga' => is_numeric($item['harga'] ?? null) ? (float) $item['harga'] : null,
                        'jumlah' => is_numeric($item['jumlah'] ?? null) ? (float) $item['jumlah'] : null,
                        'dokterId' => $this->trimOrNull($item['dokterId'] ?? null),
                        'dokterNama' => $this->trimOrNull($item['dokterNama'] ?? null),
                        'kelompokTagihanId' => $this->trimOrNull($item['kelompokTagihanId'] ?? null),
                        'kelompokTagihanNama' => $this->trimOrNull($item['kelompokTagihanNama'] ?? null),
                        'akunNomor' => $this->trimOrNull($item['akunNomor'] ?? null),
                        'akunNama' => $this->trimOrNull($item['akunNama'] ?? null),
                    ])
                    ->values()
                    ->all();

                $jumlah = is_numeric($row['jumlah'] ?? null)
                    ? (float) $row['jumlah']
                    : round((float) collect($items)->sum('jumlah'), 2);

                return [
                    'nomor' => trim((string) ($row['nomor'] ?? '')),
                    'jenisTransaksiId' => $this->trimOrNull($row['jenisTransaksiId'] ?? null),
                    'jenisTransaksiNama' => $this->trimOrNull($row['jenisTransaksiNama'] ?? null),
                    'unitId' => $this->trimOrNull($row['unitId'] ?? null),
                    'unitNama' => $this->trimOrNull($row['unitNama'] ?? null),
                    'penutupan' => $this->trimOrNull($row['penutupan'] ?? null),
                    'createdAt' => $this->trimOrNull($row['createdAt'] ?? null),
                    'jenisTagihan' => $this->trimOrNull($row['jenisTagihan'] ?? null),
                    'jumlah' => $jumlah,
                    'item' => $items,
                ];
            })
            ->values()
            ->all();

        $totalTagihan = is_numeric($kunjunganRaw['total'] ?? null)
            ? (float) $kunjunganRaw['total']
            : round((float) collect($tagihan)->sum('jumlah'), 2);

        $penjaminNama = $this->trimOrNull($kunjunganRaw['penjaminNama'] ?? null);

        return [
            'kunjungan' => [
                'kunjunganId' => trim((string) ($kunjunganRaw['kunjunganId'] ?? $kunjunganId)),
                'nomorReg' => $this->trimOrNull($kunjunganRaw['nomorReg'] ?? null),
                'tanggal' => $this->tanggalTanpaJam($kunjunganRaw['tanggal'] ?? ''),
                'rm' => $this->trimOrNull($kunjunganRaw['rm'] ?? null),
                'nama' => $this->trimOrNull($kunjunganRaw['nama'] ?? null),
                'penjaminId' => $this->trimOrNull($kunjunganRaw['penjaminId'] ?? null),
                'penjaminNama' => $penjaminNama !== null ? $this->normalisasiNamaPenjamin($penjaminNama) : null,
                'unitId' => $this->trimOrNull($kunjunganRaw['unitId'] ?? null),
                'unitNama' => $this->trimOrNull($kunjunganRaw['unitNama'] ?? null),
                'total' => $totalTagihan,
            ],
            'tagihan' => $tagihan,
        ];
    }

    public function getKandidat(
        string $jenisLayanan,
        string $startDate,
        string $endDate,
        ?string $spesialisId = null,
        ?string $dokterId = null,
        ?string $penjamin = null,
    ): Collection {
        return $this->ambilKandidat(
            $jenisLayanan,
            $startDate,
            $endDate,
            $spesialisId,
            $dokterId,
            $penjamin,
            true,
        );
    }

    public function getKandidatUntukImpor(
        string $jenisLayanan,
        string $startDate,
        string $endDate,
        ?string $spesialisId = null,
        ?string $dokterId = null,
        ?string $penjamin = null,
    ): Collection {
        return $this->ambilKandidat(
            $jenisLayanan,
            $startDate,
            $endDate,
            $spesialisId,
            $dokterId,
            $penjamin,
            false,
        );
    }

    private function ambilKandidat(
        string $jenisLayanan,
        string $startDate,
        string $endDate,
        ?string $spesialisId,
        ?string $dokterId,
        ?string $penjamin,
        bool $excludeImported,
    ): Collection {
        $rows = match ($jenisLayanan) {
            self::RAWAT_JALAN => $this->billingApiClient->getRawatJalan($startDate, $endDate),
            self::IGD => $this->billingApiClient->getIgd($startDate, $endDate),
            self::RAWAT_INAP => $this->billingApiClient->getRawatInap($startDate, $endDate),
            default => [],
        };

        $nomorRawatTerimpor = $excludeImported
            ? SimrsImportPendapatan::query()
                ->pluck('nomer_billing')
                ->filter()
                ->mapWithKeys(fn (mixed $nomor) => [(string) $nomor => true])
            : collect();

        $penjaminFilter = mb_strtolower($this->normalisasiNamaPenjamin($penjamin));

        return collect($rows)
            ->filter(fn (mixed $row) => is_array($row)
                && filled($row['id'] ?? null))
            ->when(
                filled($spesialisId),
                fn (Collection $collection) => $collection->filter(
                    fn (array $row) => (string) ($row['poliId'] ?? '') === (string) $spesialisId,
                ),
            )
            ->when(
                filled($dokterId),
                fn (Collection $collection) => $collection->filter(
                    fn (array $row) => (string) ($row['dokterId'] ?? '') === (string) $dokterId,
                ),
            )
            ->map(fn (array $row) => $this->normalisasiKunjungan($row, $jenisLayanan))
            ->when(
                $penjaminFilter !== '',
                fn (Collection $collection) => $collection->filter(
                    fn (array $row) => mb_strtolower($this->normalisasiNamaPenjamin($row['penjamin'])) === $penjaminFilter,
                ),
            )
            ->reject(fn (array $row) => $nomorRawatTerimpor->has($row['no_rawat']))
            ->values();
    }

    private function normalisasiNamaPenjamin(?string $penjamin): string
    {
        $nama = trim((string) $penjamin);

        return strcasecmp($nama, 'UMUM') === 0 ? 'Umum' : $nama;
    }

    private function normalisasiKunjungan(array $row, string $jenisLayanan): array
    {
        $isIgd = $jenisLayanan === self::IGD;
        $isRawatInap = $jenisLayanan === self::RAWAT_INAP;
        $externalId = trim((string) ($row['id'] ?? ''));
        $nomorRawat = trim((string) ($row['pxNo'] ?? $externalId));

        return [
            'external_id' => $externalId,
            'no_rawat' => $nomorRawat,
            'nomer_rekam_medis' => trim((string) ($row['nomorRm'] ?? '')),
            'tanggal_registrasi' => $this->tanggalTanpaJam($row['tanggal'] ?? ''),
            'nama_pasien' => (string) ($row['nama'] ?? ''),
            'nama_dokter' => (string) ($row['dokterNama'] ?? ''),
            'nama_poli' => $isIgd ? 'IGD' : (string) ($row['poliNama'] ?? ''),
            'status_lanjut' => match (true) {
                $isIgd => 'IGD',
                $isRawatInap => 'Rawat Inap',
                default => 'Rawat Jalan',
            },
            'penjamin' => trim((string) ($row['penjaminNama'] ?? '')),
            'no_sep' => trim((string) ($row[$isIgd ? 'noSEP' : 'noSep'] ?? '')),
        ];
    }

    private function normalizeReferensiOptions(array $rows): Collection
    {
        return collect($rows)
            ->filter(fn (mixed $row) => is_array($row) && filled($row['id'] ?? null))
            ->map(fn (array $row) => [
                'id' => (string) $row['id'],
                'nama' => trim((string) ($row['nama'] ?? '')),
            ])
            ->sortBy('nama', SORT_NATURAL | SORT_FLAG_CASE)
            ->values();
    }

    private function trimOrNull(mixed $value): ?string
    {
        return filled($value) ? trim((string) $value) : null;
    }

    private function tanggalTanpaJam(mixed $tanggal): string
    {
        return preg_split('/[T\s]/', trim((string) $tanggal), 2)[0] ?? '';
    }
}
