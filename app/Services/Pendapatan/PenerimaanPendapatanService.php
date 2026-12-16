<?php

namespace App\Services\Pendapatan;

use App\Models\Coa;
use App\Models\FakturPenjualan;
use App\Models\Pelanggan;
use App\Models\PenerimaanPenjualan;
use App\Services\Bukubesar\BukuBesarService;
use App\Services\LogAktifitasService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Collection as SupportCollection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class PenerimaanPendapatanService
{
    public function __construct(
        private readonly BukuBesarService $bukuBesarService,
        private readonly InvoicePendapatanService $invoicePendapatanService,
        private readonly LogAktifitasService $logService,
    ) {
    }

    /**
     * @param  list<int>  $pelangganIds
     * @param  list<int>  $akunBankIds
     */
    public function getIndexQuery(
        ?string $startDate = null,
        ?string $endDate = null,
        array $pelangganIds = [],
        array $akunBankIds = [],
        ?string $search = null,
    ): Builder {
        $trimmedSearch = trim((string) $search);

        return PenerimaanPenjualan::query()
            ->with([
                'pelanggan:id,kode_pelanggan,nama_pelanggan',
                'akunBank:id,kode,nama',
            ])
            ->when(
                $startDate !== null && $endDate !== null,
                fn (Builder $query) => $query->whereBetween('tanggal', [$startDate, $endDate]),
            )
            ->when(
                $pelangganIds !== [],
                fn (Builder $query) => $query->whereIn('pelanggan_id', $pelangganIds),
            )
            ->when(
                $akunBankIds !== [],
                fn (Builder $query) => $query->whereIn('akun_bank_id', $akunBankIds),
            )
            ->when($trimmedSearch !== '', function (Builder $query) use ($trimmedSearch) {
                $likeSearch = '%'.$trimmedSearch.'%';

                $query->where(function (Builder $searchQuery) use ($likeSearch) {
                    $searchQuery
                        ->where('nomer', 'like', $likeSearch)
                        ->orWhere('keterangan', 'like', $likeSearch)
                        ->orWhereHas('rincian.fakturPenjualan', function (Builder $fakturQuery) use ($likeSearch) {
                            $this->applyFakturSearchFilter($fakturQuery, $likeSearch);
                        });
                });
            })
            ->orderByDesc('tanggal')
            ->orderByDesc('id');
    }

    public function getFilterPelangganOptions(): Collection
    {
        return Pelanggan::query()
            ->orderBy('kode_pelanggan')
            ->orderBy('nama_pelanggan')
            ->get(['id', 'kode_pelanggan', 'nama_pelanggan']);
    }

    public function getFilterAkunBankOptions(): Collection
    {
        $usedBankIds = PenerimaanPenjualan::query()
            ->whereNotNull('akun_bank_id')
            ->select('akun_bank_id')
            ->distinct();

        return Coa::query()
            ->where(function (Builder $query) use ($usedBankIds) {
                $query
                    ->whereIn('id', $usedBankIds)
                    ->orWhere(fn (Builder $sub) => $sub->activeLeaf());
            })
            ->orderBy('kode')
            ->get(['id', 'kode', 'nama']);
    }

    /**
     * Ambil daftar header penerimaan untuk halaman Rekap dan daftar ID
     * yang rinciannya cocok dengan kata kunci pencarian agar otomatis terbuka.
     *
     * @param  list<int>  $pelangganIds
     * @param  list<int>  $akunBankIds
     * @return array{items: Collection<int, PenerimaanPenjualan>, autoExpandIds: list<int>}
     */
    public function getRekapRows(
        string $startDate,
        string $endDate,
        array $pelangganIds = [],
        array $akunBankIds = [],
        string $search = '',
    ): array {
        $trimmedSearch = trim($search);

        $query = $this->getIndexQuery(
            startDate: $startDate,
            endDate: $endDate,
            pelangganIds: $pelangganIds,
            akunBankIds: $akunBankIds,
            search: $trimmedSearch,
        )->withCount('rincian');

        if ($trimmedSearch !== '') {
            $likeSearch = '%'.$trimmedSearch.'%';
            $query->withCount([
                'rincian as matched_rincian_count' => function (Builder $rincianQuery) use ($likeSearch) {
                    $rincianQuery->whereHas('fakturPenjualan', function (Builder $fakturQuery) use ($likeSearch) {
                        $this->applyFakturSearchFilter($fakturQuery, $likeSearch);
                    });
                },
            ]);
        }

        $items = $query->get();
        $autoExpandIds = $trimmedSearch !== ''
            ? $items
                ->filter(fn (PenerimaanPenjualan $item) => (int) ($item->matched_rincian_count ?? 0) > 0)
                ->pluck('id')
                ->map(fn ($id) => (int) $id)
                ->values()
                ->all()
            : [];

        return [
            'items' => $items,
            'autoExpandIds' => $autoExpandIds,
        ];
    }

    /**
     * Ambil payload rincian faktur (urut tanggal_faktur ASC, nomor_faktur ASC) untuk 1 penerimaan.
     *
     * @return array{
     *     penerimaan_id: int,
     *     items: list<array<string, mixed>>,
     *     subtotal_rincian: float,
     *     has_selisih_tarif: bool,
     *     selisih_tarif: float,
     *     selisih_tarif_display: string,
     *     akun_selisih_tarif_display: string,
     *     total: float,
     *     total_display: string
     * }
     */
    public function getRekapRincianPayload(PenerimaanPenjualan $penerimaanPenjualan, bool $canViewInvoice = false): array
    {
        $penerimaanPenjualan->loadMissing('akunSelisihTarif:id,kode,nama');

        $rincianRows = $penerimaanPenjualan->rincian()
            ->with('fakturPenjualan:id,nomor_faktur,tanggal_faktur,nomer_rekam_medis,nama_pasien')
            ->leftJoin('faktur_penjualan', 'faktur_penjualan.id', '=', 'penerimaan_penjualan_rinci.faktur_penjualan_id')
            ->orderBy('faktur_penjualan.tanggal_faktur')
            ->orderBy('faktur_penjualan.nomor_faktur')
            ->orderBy('penerimaan_penjualan_rinci.id')
            ->select('penerimaan_penjualan_rinci.*')
            ->get();

        return $this->formatRekapRincianPayload($penerimaanPenjualan, $rincianRows, $canViewInvoice);
    }

    /**
     * Ambil payload rincian secara bulk (untuk tombol Expand All atau auto-expand pencarian).
     *
     * @param  list<int>  $pelangganIds
     * @param  list<int>  $akunBankIds
     * @return array<int, array<string, mixed>>
     */
    public function getRekapRincianBulkPayload(
        string $startDate,
        string $endDate,
        array $pelangganIds = [],
        array $akunBankIds = [],
        string $search = '',
        bool $canViewInvoice = false,
    ): array {
        $penerimaans = $this->getIndexQuery(
            startDate: $startDate,
            endDate: $endDate,
            pelangganIds: $pelangganIds,
            akunBankIds: $akunBankIds,
            search: $search,
        )
            ->with([
                'akunSelisihTarif:id,kode,nama',
                'rincian' => function ($rincianQuery) {
                    $rincianQuery
                        ->with('fakturPenjualan:id,nomor_faktur,tanggal_faktur,nomer_rekam_medis,nama_pasien')
                        ->leftJoin('faktur_penjualan', 'faktur_penjualan.id', '=', 'penerimaan_penjualan_rinci.faktur_penjualan_id')
                        ->orderBy('faktur_penjualan.tanggal_faktur')
                        ->orderBy('faktur_penjualan.nomor_faktur')
                        ->orderBy('penerimaan_penjualan_rinci.id')
                        ->select('penerimaan_penjualan_rinci.*');
                },
            ])
            ->get();

        $result = [];

        foreach ($penerimaans as $penerimaan) {
            $result[(int) $penerimaan->id] = $this->formatRekapRincianPayload(
                $penerimaan,
                $penerimaan->rincian,
                $canViewInvoice,
            );
        }

        return $result;
    }

    private function formatRekapRincianPayload(
        PenerimaanPenjualan $penerimaan,
        SupportCollection $rincianRows,
        bool $canViewInvoice,
    ): array {
        $items = $rincianRows->map(function ($row) use ($canViewInvoice) {
            $faktur = $row->fakturPenjualan;
            $nominalBayar = (float) $row->nominal_bayar;

            return [
                'faktur_id' => $faktur ? (int) $faktur->id : null,
                'nomor_faktur' => (string) ($faktur?->nomor_faktur ?? '-'),
                'tanggal_faktur' => optional($faktur?->tanggal_faktur)->format('Y-m-d') ?? '-',
                'nomer_rekam_medis' => (string) ($faktur?->nomer_rekam_medis ?? ''),
                'nama_pasien' => (string) ($faktur?->nama_pasien ?? ''),
                'nominal_bayar' => $nominalBayar,
                'nominal_bayar_display' => $this->formatAccountingNumber($nominalBayar),
                'faktur_link' => ($canViewInvoice && $faktur) ? route('pendapatan.invoice.read', $faktur) : null,
            ];
        })->values()->all();

        $subtotalRincian = (float) $rincianRows->sum(fn ($row) => (float) $row->nominal_bayar);
        $selisihTarif = (float) ($penerimaan->selisih_tarif ?? 0);
        $hasSelisihTarif = abs($selisihTarif) >= 0.005;
        $total = $subtotalRincian + $selisihTarif;
        $akunSelisihTarif = $penerimaan->akunSelisihTarif;
        $akunSelisihTarifDisplay = $akunSelisihTarif
            ? trim(($akunSelisihTarif->kode ?? '').' - '.($akunSelisihTarif->nama ?? ''))
            : '';

        return [
            'penerimaan_id' => (int) $penerimaan->id,
            'items' => $items,
            'subtotal_rincian' => $subtotalRincian,
            'has_selisih_tarif' => $hasSelisihTarif,
            'selisih_tarif' => $selisihTarif,
            'selisih_tarif_display' => $this->formatAccountingNumber($selisihTarif),
            'akun_selisih_tarif_display' => $akunSelisihTarifDisplay,
            'total' => $total,
            'total_display' => $this->formatAccountingNumber($total),
        ];
    }

    private function formatAccountingNumber(float $value): string
    {
        if ($value < 0) {
            return '('.number_format(abs($value), 2, ',', '.').')';
        }

        return number_format($value, 2, ',', '.');
    }

    private function applyFakturSearchFilter(Builder $fakturQuery, string $likeSearch): void
    {
        $fakturQuery->where(function (Builder $query) use ($likeSearch) {
            $query
                ->where('nomor_faktur', 'like', $likeSearch)
                ->orWhere('nomer_rekam_medis', 'like', $likeSearch)
                ->orWhere('nama_pasien', 'like', $likeSearch);
        });
    }

    public function getCoaOptions(): Collection
    {
        return Coa::query()
            ->selectableTransaction()
            ->get(['id', 'kode', 'nama']);
    }

    public function getPelangganOptions(): Collection
    {
        return Pelanggan::query()
            ->active()
            ->whereHas('fakturPenjualans', function ($query) {
                $query
                    ->whereRaw($this->outstandingInvoiceCondition())
                    ->where(function ($statusQuery) {
                        $statusQuery
                            ->whereNull('status_proses')
                            ->orWhere('status_proses', '!=', 3);
                    });
            })
            ->orderBy('kode_pelanggan')
            ->get(['id', 'kode_pelanggan', 'nama_pelanggan']);
    }

    public function getAvailableInvoicesByPelanggan(int $pelangganId): Collection
    {
        return FakturPenjualan::query()
            ->where('pelanggan_id', $pelangganId)
            ->whereRaw($this->outstandingInvoiceCondition())
            ->where(function ($statusQuery) {
                $statusQuery
                    ->whereNull('status_proses')
                    ->orWhere('status_proses', '!=', 3);
            })
            ->orderBy('tanggal_faktur')
            ->orderBy('nomor_faktur')
            ->get([
                'id',
                'nomor_faktur',
                'tanggal_faktur',
                'grandtotal',
                'sudah_terbayar',
                'nama_pasien',
                'nomer_rekam_medis',
            ]);
    }

    public function create(array $data, string $actor = 'system'): PenerimaanPenjualan
    {
        return DB::transaction(function () use ($data, $actor) {
            $selectedRincian = $this->extractSelectedRincian($data['rincian']);
            $this->validateInvoices((int) $data['pelanggan_id'], $selectedRincian);

            $penerimaanPenjualan = PenerimaanPenjualan::query()->create([
                'pelanggan_id' => $data['pelanggan_id'],
                'akun_bank_id' => $data['akun_bank_id'],
                'akun_piutang_id' => $data['akun_piutang_id'],
                'akun_selisih_tarif_id' => $data['akun_selisih_tarif_id'] ?? null,
                'nomer' => $data['nomer'],
                'tanggal' => $data['tanggal'],
                'jumlah_pembayaran' => $data['jumlah_pembayaran'],
                'selisih_tarif' => $data['selisih_tarif'] ?? 0,
                'keterangan' => $data['keterangan'] ?? null,
                'created_by' => $actor,
                'updated_by' => $actor,
            ]);

            $penerimaanPenjualan->rincian()->createMany($selectedRincian->map(fn ($row) => [
                'faktur_penjualan_id' => $row['faktur_penjualan_id'],
                'nominal_bayar' => $row['nominal_bayar'],
            ])->all());

            $this->invoicePendapatanService->increaseSudahTerbayar($selectedRincian);
            $this->bukuBesarService->syncFromPenerimaanPendapatan(
                penerimaanPenjualanId: (int) $penerimaanPenjualan->id,
                akunBankId: (int) $penerimaanPenjualan->akun_bank_id,
                akunPiutangId: (int) $penerimaanPenjualan->akun_piutang_id,
                akunSelisihTarifId: $penerimaanPenjualan->akun_selisih_tarif_id ? (int) $penerimaanPenjualan->akun_selisih_tarif_id : null,
                nomer: $penerimaanPenjualan->nomer,
                tanggal: $penerimaanPenjualan->tanggal->format('Y-m-d'),
                keterangan: $penerimaanPenjualan->keterangan,
                jumlahPembayaran: (float) $penerimaanPenjualan->jumlah_pembayaran,
                selisihTarif: (float) $penerimaanPenjualan->selisih_tarif,
            );

            $this->logService->log('Penerimaan Pendapatan', 'create', null, [
                'nomer' => $penerimaanPenjualan->nomer,
                'tanggal' => $penerimaanPenjualan->tanggal->format('Y-m-d'),
                'pelanggan_id' => $penerimaanPenjualan->pelanggan_id,
                'jumlah_pembayaran' => $penerimaanPenjualan->jumlah_pembayaran,
                'selisih_tarif' => $penerimaanPenjualan->selisih_tarif,
                'keterangan' => $penerimaanPenjualan->keterangan,
            ]);

            return $penerimaanPenjualan->load([
                'pelanggan',
                'akunBank',
                'akunPiutang',
                'akunSelisihTarif',
                'rincian.fakturPenjualan',
            ]);
        });
    }

    public function update(PenerimaanPenjualan $penerimaanPenjualan, array $data, string $actor = 'system'): PenerimaanPenjualan
    {
        return DB::transaction(function () use ($penerimaanPenjualan, $data, $actor) {
            $selectedRincian = $this->extractSelectedRincian($data['rincian']);
            $this->validateInvoices((int) $data['pelanggan_id'], $selectedRincian, $penerimaanPenjualan);

            $oldData = [
                'nomer' => $penerimaanPenjualan->nomer,
                'tanggal' => $penerimaanPenjualan->tanggal->format('Y-m-d'),
                'jumlah_pembayaran' => $penerimaanPenjualan->jumlah_pembayaran,
                'selisih_tarif' => $penerimaanPenjualan->selisih_tarif,
                'keterangan' => $penerimaanPenjualan->keterangan,
            ];

            $oldRincian = $penerimaanPenjualan->rincian()
                ->get(['faktur_penjualan_id', 'nominal_bayar'])
                ->map(fn ($item) => [
                    'faktur_penjualan_id' => (int) $item->faktur_penjualan_id,
                    'nominal_bayar' => (float) $item->nominal_bayar,
                ]);

            $this->invoicePendapatanService->decreaseSudahTerbayar($oldRincian);

            $penerimaanPenjualan->update([
                'akun_bank_id' => $data['akun_bank_id'],
                'akun_piutang_id' => $data['akun_piutang_id'],
                'akun_selisih_tarif_id' => $data['akun_selisih_tarif_id'] ?? null,
                'nomer' => $data['nomer'],
                'tanggal' => $data['tanggal'],
                'jumlah_pembayaran' => $data['jumlah_pembayaran'],
                'selisih_tarif' => $data['selisih_tarif'] ?? 0,
                'keterangan' => $data['keterangan'] ?? null,
                'updated_by' => $actor,
            ]);

            $penerimaanPenjualan->rincian()->delete();
            $penerimaanPenjualan->rincian()->createMany($selectedRincian->map(fn ($row) => [
                'faktur_penjualan_id' => $row['faktur_penjualan_id'],
                'nominal_bayar' => $row['nominal_bayar'],
            ])->all());

            $this->invoicePendapatanService->increaseSudahTerbayar($selectedRincian);
            $this->bukuBesarService->syncFromPenerimaanPendapatan(
                penerimaanPenjualanId: (int) $penerimaanPenjualan->id,
                akunBankId: (int) $penerimaanPenjualan->akun_bank_id,
                akunPiutangId: (int) $penerimaanPenjualan->akun_piutang_id,
                akunSelisihTarifId: $penerimaanPenjualan->akun_selisih_tarif_id ? (int) $penerimaanPenjualan->akun_selisih_tarif_id : null,
                nomer: $penerimaanPenjualan->nomer,
                tanggal: $penerimaanPenjualan->tanggal->format('Y-m-d'),
                keterangan: $penerimaanPenjualan->keterangan,
                jumlahPembayaran: (float) $penerimaanPenjualan->jumlah_pembayaran,
                selisihTarif: (float) $penerimaanPenjualan->selisih_tarif,
            );

            $this->logService->log('Penerimaan Pendapatan', 'update', $oldData, [
                'nomer' => $penerimaanPenjualan->nomer,
                'tanggal' => $penerimaanPenjualan->tanggal->format('Y-m-d'),
                'jumlah_pembayaran' => $penerimaanPenjualan->jumlah_pembayaran,
                'selisih_tarif' => $penerimaanPenjualan->selisih_tarif,
                'keterangan' => $penerimaanPenjualan->keterangan,
            ]);

            return $penerimaanPenjualan->load([
                'pelanggan',
                'akunBank',
                'akunPiutang',
                'akunSelisihTarif',
                'rincian.fakturPenjualan',
            ]);
        });
    }

    public function delete(PenerimaanPenjualan $penerimaanPenjualan): void
    {
        DB::transaction(function () use ($penerimaanPenjualan) {
            $this->logService->log('Penerimaan Pendapatan', 'delete', [
                'nomer' => $penerimaanPenjualan->nomer,
                'tanggal' => $penerimaanPenjualan->tanggal->format('Y-m-d'),
                'pelanggan_id' => $penerimaanPenjualan->pelanggan_id,
                'jumlah_pembayaran' => $penerimaanPenjualan->jumlah_pembayaran,
                'selisih_tarif' => $penerimaanPenjualan->selisih_tarif,
                'keterangan' => $penerimaanPenjualan->keterangan,
            ]);

            $rincian = $penerimaanPenjualan->rincian()
                ->get(['faktur_penjualan_id', 'nominal_bayar'])
                ->map(fn ($item) => [
                    'faktur_penjualan_id' => (int) $item->faktur_penjualan_id,
                    'nominal_bayar' => (float) $item->nominal_bayar,
                ]);

            $this->bukuBesarService->deleteBySource('Penerimaan Pendapatan', (int) $penerimaanPenjualan->id);
            $this->invoicePendapatanService->decreaseSudahTerbayar($rincian);
            $penerimaanPenjualan->rincian()->delete();
            $penerimaanPenjualan->delete();
        });
    }

    public function findById(int $id, bool $includeInvoice = false): ?PenerimaanPenjualan
    {
        $relations = [
            'pelanggan',
            'akunBank',
            'akunPiutang',
            'rincian',
        ];

        if ($includeInvoice) {
            $relations[] = 'rincian.fakturPenjualan';
        }

        return PenerimaanPenjualan::query()
            ->with($relations)
            ->find($id);
    }

    private function extractSelectedRincian(array $rincian): SupportCollection
    {
        return collect($rincian)
            ->filter(fn ($row) => filter_var($row['check'] ?? false, FILTER_VALIDATE_BOOLEAN))
            ->map(fn ($row) => [
                'faktur_penjualan_id' => (int) $row['faktur_penjualan_id'],
                'nominal_bayar' => (float) ($row['nominal_bayar'] ?? 0),
            ])
            ->values();
    }

    private function validateInvoices(int $pelangganId, SupportCollection $selectedRincian, ?PenerimaanPenjualan $current = null): void
    {
        if ($selectedRincian->isEmpty()) {
            throw new InvalidArgumentException('Minimal satu faktur harus dicentang.');
        }

        $invoiceIds = $selectedRincian->pluck('faktur_penjualan_id')->filter()->unique()->all();
        $invoices = FakturPenjualan::query()->whereIn('id', $invoiceIds)->get()->keyBy('id');

        $oldPayments = $current
            ? $current->rincian()->pluck('nominal_bayar', 'faktur_penjualan_id')->map(fn ($v) => (float) $v)->all()
            : [];

        foreach ($selectedRincian as $row) {
            $invoiceId = (int) $row['faktur_penjualan_id'];
            /** @var FakturPenjualan|null $faktur */
            $faktur = $invoices->get($invoiceId);

            if (! $faktur) {
                throw new InvalidArgumentException("Faktur dengan ID {$invoiceId} tidak ditemukan.");
            }

            if ((int) $faktur->pelanggan_id !== $pelangganId) {
                throw new InvalidArgumentException("Faktur [{$faktur->nomor_faktur}] bukan milik pelanggan yang dipilih.");
            }

            $oldPaid = (float) ($oldPayments[$invoiceId] ?? 0);
            $sisaTagihan = max(0, ((float) $faktur->grandtotal - (float) $faktur->sudah_terbayar) + $oldPaid);
            $maxBayar = max($sisaTagihan, (float) round($sisaTagihan));
            $nominalBayar = (float) $row['nominal_bayar'];

            if ($nominalBayar - $maxBayar > 0.0001) {
                throw new InvalidArgumentException("Nominal bayar faktur [{$faktur->nomor_faktur}] melebihi sisa tagihan.");
            }
        }
    }

    private function outstandingInvoiceCondition(): string
    {
        if (DB::connection()->getDriverName() === 'sqlite') {
            return 'CAST(COALESCE(grandtotal, 0) AS INTEGER) > CAST(COALESCE(sudah_terbayar, 0) AS INTEGER)';
        }

        return 'FLOOR(COALESCE(grandtotal, 0)) > FLOOR(COALESCE(sudah_terbayar, 0))';
    }
}
