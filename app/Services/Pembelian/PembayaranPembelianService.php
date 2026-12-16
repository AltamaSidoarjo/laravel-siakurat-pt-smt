<?php

namespace App\Services\Pembelian;

use App\Models\Coa;
use App\Models\FakturPembelian;
use App\Models\PembayaranPembelian;
use App\Models\Supplier;
use App\Services\Bukubesar\BukuBesarService;
use App\Services\LogAktifitasService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Collection as SupportCollection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class PembayaranPembelianService
{
    public function __construct(
        private readonly BukuBesarService $bukuBesarService,
        private readonly InvoicePembelianService $invoicePembelianService,
        private readonly LogAktifitasService $logService,
    ) {
    }

    /**
     * @param  list<int>  $supplierIds
     * @param  list<int>  $akunBankIds
     */
    public function getIndexQuery(
        ?string $startDate = null,
        ?string $endDate = null,
        array $supplierIds = [],
        array $akunBankIds = [],
        ?string $search = null,
    ): Builder {
        $trimmedSearch = trim((string) $search);

        return PembayaranPembelian::query()
            ->with([
                'supplier:id,kode_supplier,nama_supplier',
                'akunBank:id,kode,nama',
                'akunPotonganAdmin:id,kode,nama',
            ])
            ->when(
                $startDate !== null && $endDate !== null,
                fn (Builder $query) => $query->betweenDates($startDate, $endDate),
            )
            ->when(
                $supplierIds !== [],
                fn (Builder $query) => $query->whereIn('supplier_id', $supplierIds),
            )
            ->when(
                $akunBankIds !== [],
                fn (Builder $query) => $query->whereIn('akun_bank_id', $akunBankIds),
            )
            ->when($trimmedSearch !== '', function (Builder $query) use ($trimmedSearch) {
                $likeSearch = '%'.$trimmedSearch.'%';

                $query->where(function (Builder $searchQuery) use ($likeSearch) {
                    $searchQuery
                        ->where('nomer_pembayaran', 'like', $likeSearch)
                        ->orWhere('keterangan', 'like', $likeSearch)
                        ->orWhereHas('rincian.fakturPembelian', function (Builder $fakturQuery) use ($likeSearch) {
                            $this->applyFakturSearchFilter($fakturQuery, $likeSearch);
                        });
                });
            })
            ->orderByDesc('tanggal')
            ->orderByDesc('id');
    }

    public function getFilterSupplierOptions(): Collection
    {
        return Supplier::query()
            ->orderBy('kode_supplier')
            ->orderBy('nama_supplier')
            ->get(['id', 'kode_supplier', 'nama_supplier']);
    }

    public function getFilterAkunBankOptions(): Collection
    {
        $usedBankIds = PembayaranPembelian::query()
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
     * Ambil daftar header pembayaran untuk halaman Rekap dan daftar ID
     * yang rinciannya cocok dengan kata kunci pencarian agar otomatis terbuka.
     *
     * @param  list<int>  $supplierIds
     * @param  list<int>  $akunBankIds
     * @return array{items: Collection<int, PembayaranPembelian>, autoExpandIds: list<int>}
     */
    public function getRekapRows(
        string $startDate,
        string $endDate,
        array $supplierIds = [],
        array $akunBankIds = [],
        string $search = '',
    ): array {
        $trimmedSearch = trim($search);

        $query = $this->getIndexQuery(
            startDate: $startDate,
            endDate: $endDate,
            supplierIds: $supplierIds,
            akunBankIds: $akunBankIds,
            search: $trimmedSearch,
        )->withCount('rincian');

        if ($trimmedSearch !== '') {
            $likeSearch = '%'.$trimmedSearch.'%';
            $query->withCount([
                'rincian as matched_rincian_count' => function (Builder $rincianQuery) use ($likeSearch) {
                    $rincianQuery->whereHas('fakturPembelian', function (Builder $fakturQuery) use ($likeSearch) {
                        $this->applyFakturSearchFilter($fakturQuery, $likeSearch);
                    });
                },
            ]);
        }

        $items = $query->get();
        $autoExpandIds = $trimmedSearch !== ''
            ? $items
                ->filter(fn (PembayaranPembelian $item) => (int) ($item->matched_rincian_count ?? 0) > 0)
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
     * Ambil payload rincian faktur (urut tanggal_faktur ASC, nomer_faktur ASC) untuk 1 pembayaran.
     *
     * @return array{
     *     pembayaran_id: int,
     *     items: list<array<string, mixed>>,
     *     subtotal_rincian: float,
     *     has_potongan_admin: bool,
     *     potongan_admin: float,
     *     potongan_admin_display: string,
     *     akun_potongan_admin_display: string,
     *     total: float,
     *     total_display: string
     * }
     */
    public function getRekapRincianPayload(PembayaranPembelian $pembayaranPembelian, bool $canViewInvoice = false): array
    {
        $pembayaranPembelian->loadMissing('akunPotonganAdmin:id,kode,nama');

        $rincianRows = $pembayaranPembelian->rincian()
            ->with('fakturPembelian:id,nomer_faktur,tanggal_faktur')
            ->leftJoin('faktur_pembelian', 'faktur_pembelian.id', '=', 'pembayaran_pembelian_rinci.faktur_pembelian_id')
            ->orderBy('faktur_pembelian.tanggal_faktur')
            ->orderBy('faktur_pembelian.nomer_faktur')
            ->orderBy('pembayaran_pembelian_rinci.id')
            ->select('pembayaran_pembelian_rinci.*')
            ->get();

        return $this->formatRekapRincianPayload($pembayaranPembelian, $rincianRows, $canViewInvoice);
    }

    /**
     * Ambil payload rincian secara bulk (untuk tombol Expand All atau auto-expand pencarian).
     *
     * @param  list<int>  $supplierIds
     * @param  list<int>  $akunBankIds
     * @return array<int, array<string, mixed>>
     */
    public function getRekapRincianBulkPayload(
        string $startDate,
        string $endDate,
        array $supplierIds = [],
        array $akunBankIds = [],
        string $search = '',
        bool $canViewInvoice = false,
    ): array {
        $pembayarans = $this->getIndexQuery(
            startDate: $startDate,
            endDate: $endDate,
            supplierIds: $supplierIds,
            akunBankIds: $akunBankIds,
            search: $search,
        )
            ->with([
                'akunPotonganAdmin:id,kode,nama',
                'rincian' => function ($rincianQuery) {
                    $rincianQuery
                        ->with('fakturPembelian:id,nomer_faktur,tanggal_faktur')
                        ->leftJoin('faktur_pembelian', 'faktur_pembelian.id', '=', 'pembayaran_pembelian_rinci.faktur_pembelian_id')
                        ->orderBy('faktur_pembelian.tanggal_faktur')
                        ->orderBy('faktur_pembelian.nomer_faktur')
                        ->orderBy('pembayaran_pembelian_rinci.id')
                        ->select('pembayaran_pembelian_rinci.*');
                },
            ])
            ->get();

        $result = [];

        foreach ($pembayarans as $pembayaran) {
            $result[(int) $pembayaran->id] = $this->formatRekapRincianPayload(
                $pembayaran,
                $pembayaran->rincian,
                $canViewInvoice,
            );
        }

        return $result;
    }

    private function formatRekapRincianPayload(
        PembayaranPembelian $pembayaran,
        SupportCollection $rincianRows,
        bool $canViewInvoice,
    ): array {
        $items = $rincianRows->map(function ($row) use ($canViewInvoice) {
            $faktur = $row->fakturPembelian;
            $nominalBayar = (float) $row->nominal_bayar;

            return [
                'faktur_id' => $faktur ? (int) $faktur->id : null,
                'nomer_faktur' => (string) ($faktur?->nomer_faktur ?? '-'),
                'tanggal_faktur' => optional($faktur?->tanggal_faktur)->format('Y-m-d') ?? '-',
                'nominal_bayar' => $nominalBayar,
                'nominal_bayar_display' => $this->formatAccountingNumber($nominalBayar),
                'faktur_link' => ($canViewInvoice && $faktur) ? route('pembelian.invoice.read', $faktur) : null,
            ];
        })->values()->all();

        $subtotalRincian = (float) $rincianRows->sum(fn ($row) => (float) $row->nominal_bayar);
        $potonganAdminRaw = (float) ($pembayaran->potongan_admin ?? 0);
        $hasPotonganAdmin = abs($potonganAdminRaw) >= 0.005;
        $potonganAdminSigned = $hasPotonganAdmin ? -$potonganAdminRaw : 0.0;
        $total = $subtotalRincian + $potonganAdminSigned;
        $akunPotonganAdmin = $pembayaran->akunPotonganAdmin;
        $akunPotonganAdminDisplay = $akunPotonganAdmin
            ? trim(($akunPotonganAdmin->kode ?? '').' - '.($akunPotonganAdmin->nama ?? ''), ' -')
            : '';

        return [
            'pembayaran_id' => (int) $pembayaran->id,
            'items' => $items,
            'subtotal_rincian' => $subtotalRincian,
            'has_potongan_admin' => $hasPotonganAdmin,
            'potongan_admin' => $potonganAdminSigned,
            'potongan_admin_display' => $this->formatAccountingNumber($potonganAdminSigned),
            'akun_potongan_admin_display' => $akunPotonganAdminDisplay,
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
        $fakturQuery->where('nomer_faktur', 'like', $likeSearch);
    }

    public function getCoaOptions(): Collection
    {
        return Coa::query()
            ->selectableTransaction()
            ->get(['id', 'kode', 'nama']);
    }

    public function getSupplierOptions(): Collection
    {
        return Supplier::query()
            ->where('status_aktif', true)
            ->whereHas('fakturPembelians', function ($query) {
                $query
                    ->whereRaw($this->outstandingInvoiceCondition())
                    ->where(function ($statusQuery) {
                        $statusQuery
                            ->whereNull('status_proses')
                            ->orWhere('status_proses', '!=', '1');
                    });
            })
            ->orderBy('kode_supplier')
            ->get(['id', 'kode_supplier', 'nama_supplier']);
    }

    public function getAvailableInvoicesBySupplier(int $supplierId): Collection
    {
        return FakturPembelian::query()
            ->where('supplier_id', $supplierId)
            ->whereRaw($this->outstandingInvoiceCondition())
            ->where(function ($statusQuery) {
                $statusQuery
                    ->whereNull('status_proses')
                    ->orWhere('status_proses', '!=', '1');
            })
            ->orderBy('tanggal_faktur')
            ->orderBy('nomer_faktur')
            ->get([
                'id',
                'nomer_faktur',
                'tanggal_faktur',
                'grandtotal',
                'sudah_terbayar',
            ]);
    }

    public function create(array $data, string $actor = 'system'): PembayaranPembelian
    {
        return DB::transaction(function () use ($data, $actor) {
            $selectedRincian = $this->extractSelectedRincian($data['rincian']);
            $this->validateInvoices((int) $data['supplier_id'], $selectedRincian);

            $pembayaranPembelian = PembayaranPembelian::query()->create([
                'supplier_id' => $data['supplier_id'],
                'akun_bank_id' => $data['akun_bank_id'],
                'akun_hutang_id' => $data['akun_hutang_id'],
                'akun_potongan_admin_id' => $data['akun_potongan_admin_id'] ?? null,
                'nomer_pembayaran' => $data['nomer_pembayaran'],
                'tanggal' => $data['tanggal'],
                'total_bayar' => $data['total_bayar'],
                'potongan_admin' => $data['potongan_admin'] ?? 0,
                'keterangan' => $data['keterangan'] ?? null,
                'created_by' => $actor,
                'updated_by' => $actor,
            ]);

            $pembayaranPembelian->rincian()->createMany($selectedRincian->map(fn ($row) => [
                'faktur_pembelian_id' => $row['faktur_pembelian_id'],
                'nominal_bayar' => $row['nominal_bayar'],
            ])->all());

            $this->invoicePembelianService->increaseSudahTerbayar($selectedRincian);
            $this->bukuBesarService->syncFromPembayaranPembelian(
                (int) $pembayaranPembelian->id,
                (int) $pembayaranPembelian->akun_bank_id,
                (int) $pembayaranPembelian->akun_hutang_id,
                $pembayaranPembelian->akun_potongan_admin_id ? (int) $pembayaranPembelian->akun_potongan_admin_id : null,
                $pembayaranPembelian->nomer_pembayaran,
                $pembayaranPembelian->tanggal->format('Y-m-d'),
                $pembayaranPembelian->keterangan,
                (float) $pembayaranPembelian->total_bayar,
                (float) $pembayaranPembelian->potongan_admin,
            );

            $this->logService->log('Pembayaran Pembelian', 'create', null, [
                'nomer_pembayaran' => $pembayaranPembelian->nomer_pembayaran,
                'tanggal' => $pembayaranPembelian->tanggal->format('Y-m-d'),
                'supplier_id' => $pembayaranPembelian->supplier_id,
                'total_bayar' => $pembayaranPembelian->total_bayar,
                'potongan_admin' => $pembayaranPembelian->potongan_admin,
                'keterangan' => $pembayaranPembelian->keterangan,
            ]);

            return $pembayaranPembelian->load([
                'supplier',
                'akunBank',
                'akunHutang',
                'akunPotonganAdmin',
                'rincian.fakturPembelian',
            ]);
        });
    }

    public function update(PembayaranPembelian $pembayaranPembelian, array $data, string $actor = 'system'): PembayaranPembelian
    {
        return DB::transaction(function () use ($pembayaranPembelian, $data, $actor) {
            $selectedRincian = $this->extractSelectedRincian($data['rincian']);
            $this->validateInvoices((int) $data['supplier_id'], $selectedRincian, $pembayaranPembelian);

            $oldData = [
                'nomer_pembayaran' => $pembayaranPembelian->nomer_pembayaran,
                'tanggal' => $pembayaranPembelian->tanggal->format('Y-m-d'),
                'total_bayar' => $pembayaranPembelian->total_bayar,
                'potongan_admin' => $pembayaranPembelian->potongan_admin,
                'keterangan' => $pembayaranPembelian->keterangan,
            ];

            $oldRincian = $pembayaranPembelian->rincian()
                ->get(['faktur_pembelian_id', 'nominal_bayar'])
                ->map(fn ($item) => [
                    'faktur_pembelian_id' => (int) $item->faktur_pembelian_id,
                    'nominal_bayar' => (float) $item->nominal_bayar,
                ]);

            $this->invoicePembelianService->decreaseSudahTerbayar($oldRincian);

            $pembayaranPembelian->update([
                'akun_bank_id' => $data['akun_bank_id'],
                'akun_hutang_id' => $data['akun_hutang_id'],
                'akun_potongan_admin_id' => $data['akun_potongan_admin_id'] ?? null,
                'nomer_pembayaran' => $data['nomer_pembayaran'],
                'tanggal' => $data['tanggal'],
                'total_bayar' => $data['total_bayar'],
                'potongan_admin' => $data['potongan_admin'] ?? 0,
                'keterangan' => $data['keterangan'] ?? null,
                'updated_by' => $actor,
            ]);

            $pembayaranPembelian->rincian()->delete();
            $pembayaranPembelian->rincian()->createMany($selectedRincian->map(fn ($row) => [
                'faktur_pembelian_id' => $row['faktur_pembelian_id'],
                'nominal_bayar' => $row['nominal_bayar'],
            ])->all());

            $this->invoicePembelianService->increaseSudahTerbayar($selectedRincian);
            $this->bukuBesarService->syncFromPembayaranPembelian(
                (int) $pembayaranPembelian->id,
                (int) $pembayaranPembelian->akun_bank_id,
                (int) $pembayaranPembelian->akun_hutang_id,
                $pembayaranPembelian->akun_potongan_admin_id ? (int) $pembayaranPembelian->akun_potongan_admin_id : null,
                $pembayaranPembelian->nomer_pembayaran,
                $pembayaranPembelian->tanggal->format('Y-m-d'),
                $pembayaranPembelian->keterangan,
                (float) $pembayaranPembelian->total_bayar,
                (float) $pembayaranPembelian->potongan_admin,
            );

            $this->logService->log('Pembayaran Pembelian', 'update', $oldData, [
                'nomer_pembayaran' => $pembayaranPembelian->nomer_pembayaran,
                'tanggal' => $pembayaranPembelian->tanggal->format('Y-m-d'),
                'total_bayar' => $pembayaranPembelian->total_bayar,
                'potongan_admin' => $pembayaranPembelian->potongan_admin,
                'keterangan' => $pembayaranPembelian->keterangan,
            ]);

            return $pembayaranPembelian->load([
                'supplier',
                'akunBank',
                'akunHutang',
                'akunPotonganAdmin',
                'rincian.fakturPembelian',
            ]);
        });
    }

    public function delete(PembayaranPembelian $pembayaranPembelian): void
    {
        DB::transaction(function () use ($pembayaranPembelian) {
            $this->logService->log('Pembayaran Pembelian', 'delete', [
                'nomer_pembayaran' => $pembayaranPembelian->nomer_pembayaran,
                'tanggal' => $pembayaranPembelian->tanggal->format('Y-m-d'),
                'supplier_id' => $pembayaranPembelian->supplier_id,
                'total_bayar' => $pembayaranPembelian->total_bayar,
                'potongan_admin' => $pembayaranPembelian->potongan_admin,
                'keterangan' => $pembayaranPembelian->keterangan,
            ]);

            $rincian = $pembayaranPembelian->rincian()
                ->get(['faktur_pembelian_id', 'nominal_bayar'])
                ->map(fn ($item) => [
                    'faktur_pembelian_id' => (int) $item->faktur_pembelian_id,
                    'nominal_bayar' => (float) $item->nominal_bayar,
                ]);

            $this->bukuBesarService->deleteBySource('Pembayaran Pembelian', (int) $pembayaranPembelian->id);
            $this->invoicePembelianService->decreaseSudahTerbayar($rincian);
            $pembayaranPembelian->rincian()->delete();
            $pembayaranPembelian->delete();
        });
    }

    private function extractSelectedRincian(array $rincian): SupportCollection
    {
        return collect($rincian)
            ->filter(fn ($row) => filter_var($row['check'] ?? false, FILTER_VALIDATE_BOOLEAN))
            ->map(fn ($row) => [
                'faktur_pembelian_id' => (int) $row['faktur_pembelian_id'],
                'nominal_bayar' => (float) ($row['nominal_bayar'] ?? 0),
            ])
            ->values();
    }

    private function outstandingInvoiceCondition(): string
    {
        if (DB::connection()->getDriverName() === 'sqlite') {
            return 'CAST(COALESCE(grandtotal, 0) AS INTEGER) > CAST(COALESCE(sudah_terbayar, 0) AS INTEGER)';
        }

        return 'FLOOR(COALESCE(grandtotal, 0)) > FLOOR(COALESCE(sudah_terbayar, 0))';
    }

    private function validateInvoices(int $supplierId, SupportCollection $selectedRincian, ?PembayaranPembelian $current = null): void
    {
        if ($selectedRincian->isEmpty()) {
            throw new InvalidArgumentException('Minimal satu faktur harus dicentang.');
        }

        $invoiceIds = $selectedRincian->pluck('faktur_pembelian_id')->filter()->unique()->all();
        $invoices = FakturPembelian::query()->whereIn('id', $invoiceIds)->get()->keyBy('id');

        $oldPayments = $current
            ? $current->rincian()->pluck('nominal_bayar', 'faktur_pembelian_id')->map(fn ($v) => (float) $v)->all()
            : [];

        foreach ($selectedRincian as $row) {
            $invoiceId = (int) $row['faktur_pembelian_id'];
            /** @var FakturPembelian|null $faktur */
            $faktur = $invoices->get($invoiceId);

            if (! $faktur) {
                throw new InvalidArgumentException("Faktur dengan ID {$invoiceId} tidak ditemukan.");
            }

            if ((int) $faktur->supplier_id !== $supplierId) {
                throw new InvalidArgumentException("Faktur [{$faktur->nomer_faktur}] bukan milik supplier yang dipilih.");
            }

            $oldPaid = (float) ($oldPayments[$invoiceId] ?? 0);
            $sisaTagihan = max(0, ((float) $faktur->grandtotal - (float) $faktur->sudah_terbayar) + $oldPaid);
            $maxBayar = max($sisaTagihan, (float) round($sisaTagihan));
            $nominalBayar = (float) $row['nominal_bayar'];

            if ($nominalBayar - $maxBayar > 0.0001) {
                throw new InvalidArgumentException("Nominal bayar faktur [{$faktur->nomer_faktur}] melebihi sisa tagihan.");
            }
        }
    }
}
