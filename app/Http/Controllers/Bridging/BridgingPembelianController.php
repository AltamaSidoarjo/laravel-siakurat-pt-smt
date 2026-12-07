<?php

namespace App\Http\Controllers\Bridging;

use App\Http\Controllers\Concerns\AppliesDataTableSorting;
use App\Http\Controllers\Concerns\FormatsDataTableDates;
use App\Http\Controllers\Controller;
use App\Http\Requests\Bridging\BulkDeleteBridgingPembelianRequest;
use App\Http\Requests\Bridging\ImportPembelianNonMedisRequest;
use App\Http\Requests\Bridging\ImportPembelianObatRequest;
use App\Models\FakturPembelian;
use App\Services\Bridging\BridgingPembelianService;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Yajra\DataTables\Facades\DataTables;

class BridgingPembelianController extends Controller
{
    use AppliesDataTableSorting;
    use FormatsDataTableDates;

    public function __construct(
        private readonly BridgingPembelianService $bridgingPembelianService,
    ) {
    }

    public function index(Request $request): View
    {
        [$startDate, $endDate] = $this->resolveDateRange($request);

        return view('bridging.pembelian.index', [
            'page' => 'app',
            'startDate' => $startDate,
            'endDate' => $endDate,
            'results' => session('bridging_pembelian_results', []),
            'message' => session('bridging_pembelian_message'),
        ]);
    }

    public function loadImportedData(Request $request): JsonResponse
    {
        [$startDate, $endDate] = $this->resolveDateRange($request);

        $baseQuery = $this->bridgingPembelianService->getQueryHasilImport($startDate, $endDate);
        $grandTotalQuery = clone $baseQuery;

        $this->applyImportedDataTableSearch($grandTotalQuery, $request);

        return DataTables::eloquent($baseQuery)
            ->filter(function (EloquentBuilder $query) use ($request) {
                $this->applyImportedDataTableSearch($query, $request);
            }, false)
            ->order(fn (EloquentBuilder $query) => $this->applyImportedDataTableOrder($query, $request))
            ->addColumn('checkbox', fn (FakturPembelian $item) => $item->nomer_faktur)
            ->addColumn('tanggal_faktur_display', fn (FakturPembelian $item) => $this->formatDataTableDate($item->tanggal_faktur))
            ->addColumn('tanggal_jatuh_tempo_display', fn (FakturPembelian $item) => $this->formatDataTableDate($item->tanggal_jatuh_tempo))
            ->addColumn('nama_supplier', fn (FakturPembelian $item) => $item->supplier?->nama_supplier)
            ->addColumn('grandtotal_display', fn (FakturPembelian $item) => number_format((float) $item->grandtotal, 0, ',', '.'))
            ->with('grandTotal', fn () => (float) $grandTotalQuery->sum('grandtotal'))
            ->toJson();
    }

    public function tarikPembelianObat(Request $request): View
    {
        [$startDate, $endDate] = $this->resolveDateRange($request);

        return view('bridging.pembelian.tarik-obat', [
            'page' => 'app',
            'startDate' => $startDate,
            'endDate' => $endDate,
        ]);
    }

    public function loadTagihanObat(Request $request): JsonResponse
    {
        [$startDate, $endDate] = $this->resolveDateRange($request);

        $query = $this->bridgingPembelianService->getKandidatPembelianObatQuery($startDate, $endDate);

        return DataTables::of($query)
            ->filter(function (Builder $query) use ($request) {
                $this->applyTagihanObatDataTableSearch($query, $request);
            }, false)
            ->filterColumn('p.tgl_faktur', fn (Builder $query, string $keyword) => $this->applyDataTableDateFilter($query, 'p.tgl_faktur', $keyword))
            ->filterColumn('p.tgl_pesan', fn (Builder $query, string $keyword) => $this->applyDataTableDateFilter($query, 'p.tgl_pesan', $keyword))
            ->filterColumn('p.tgl_tempo', fn (Builder $query, string $keyword) => $this->applyDataTableDateFilter($query, 'p.tgl_tempo', $keyword))
            ->editColumn('tgl_faktur', fn (object $item) => $this->formatDataTableDate($item->tgl_faktur))
            ->editColumn('tgl_pesan', fn (object $item) => $this->formatDataTableDate($item->tgl_pesan))
            ->editColumn('tgl_tempo', fn (object $item) => $this->formatDataTableDate($item->tgl_tempo))
            ->toJson();
    }

    public function processImportObat(ImportPembelianObatRequest $request): RedirectResponse
    {
        $results = $this->bridgingPembelianService->imporBanyakPembelianObat(
            $request->validated('selectedNoTransaksi'),
            $request->validated('jenisProses'),
            $request->validated('metodeTanggalPengakuan'),
            auth()->user()?->name ?? auth()->user()?->email ?? 'system',
        );

        return redirect()
            ->route('bridging.pembelian.index')
            ->with('bridging_pembelian_results', $results)
            ->with('bridging_pembelian_message', 'Proses import pembelian obat & BHP selesai.');
    }

    public function tarikPembelianNonMedis(Request $request): View
    {
        [$startDate, $endDate] = $this->resolveDateRange($request);

        return view('bridging.pembelian.tarik-nonmedis', [
            'page' => 'app',
            'startDate' => $startDate,
            'endDate' => $endDate,
        ]);
    }

    public function loadTagihanNonMedis(Request $request): JsonResponse
    {
        [$startDate, $endDate] = $this->resolveDateRange($request);

        return DataTables::collection(
            $this->bridgingPembelianService->getKandidatPembelianNonMedis($startDate, $endDate)
        )->toJson();
    }

    public function processImportNonMedis(ImportPembelianNonMedisRequest $request): RedirectResponse
    {
        $results = $this->bridgingPembelianService->imporBanyakPembelianNonMedis(
            $request->validated('selectedNoTransaksi'),
            $request->validated('jenisProses'),
            auth()->user()?->name ?? auth()->user()?->email ?? 'system',
        );

        return redirect()
            ->route('bridging.pembelian.index')
            ->with('bridging_pembelian_results', $results)
            ->with('bridging_pembelian_message', 'Proses import pembelian barang non medis selesai.');
    }

    public function destroyBulk(BulkDeleteBridgingPembelianRequest $request): RedirectResponse
    {
        $results = $this->bridgingPembelianService->hapusBanyak(
            $request->validated('selectedNoTransaksi'),
        );

        return redirect()
            ->route('bridging.pembelian.index')
            ->with('bridging_pembelian_results', $results)
            ->with('bridging_pembelian_message', 'Proses hapus selesai.');
    }

    private function resolveDateRange(Request $request): array
    {
        $startDate = $request->date('startDate')?->format('Y-m-d') ?? now()->startOfMonth()->format('Y-m-d');
        $endDate = $request->date('endDate')?->format('Y-m-d') ?? now()->format('Y-m-d');

        return [$startDate, $endDate];
    }

    private function applyImportedDataTableOrder(EloquentBuilder $query, Request $request): void
    {
        $sortSupplier = function (EloquentBuilder $q, string $dir): void {
            $this->joinSortRelation($q, 'faktur_pembelian', 'supplier as sort_supplier', 'faktur_pembelian.supplier_id', 'sort_supplier.id');
            $q->orderBy('sort_supplier.nama_supplier', $dir)->orderBy('faktur_pembelian.id', $dir);
        };

        $this->applyDataTableSorting(
            $query,
            $request,
            [
                'nomer_faktur' => fn (EloquentBuilder $q, string $dir) => $q->orderBy('faktur_pembelian.nomer_faktur', $dir),
                'tanggal_faktur' => fn (EloquentBuilder $q, string $dir) => $q->orderBy('faktur_pembelian.tanggal_faktur', $dir)->orderBy('faktur_pembelian.id', $dir),
                'tanggal_faktur_display' => fn (EloquentBuilder $q, string $dir) => $q->orderBy('faktur_pembelian.tanggal_faktur', $dir)->orderBy('faktur_pembelian.id', $dir),
                'tanggal_jatuh_tempo' => fn (EloquentBuilder $q, string $dir) => $q->orderBy('faktur_pembelian.tanggal_jatuh_tempo', $dir)->orderBy('faktur_pembelian.id', $dir),
                'tanggal_jatuh_tempo_display' => fn (EloquentBuilder $q, string $dir) => $q->orderBy('faktur_pembelian.tanggal_jatuh_tempo', $dir)->orderBy('faktur_pembelian.id', $dir),
                'supplier.nama_supplier' => $sortSupplier,
                'nama_supplier' => $sortSupplier,
                'kode_bangsal' => fn (EloquentBuilder $q, string $dir) => $q->orderBy('faktur_pembelian.kode_bangsal', $dir),
                'kategori_faktur' => fn (EloquentBuilder $q, string $dir) => $q->orderBy('faktur_pembelian.kategori_faktur', $dir),
                'grandtotal' => fn (EloquentBuilder $q, string $dir) => $q->orderBy('faktur_pembelian.grandtotal', $dir),
                'grandtotal_display' => fn (EloquentBuilder $q, string $dir) => $q->orderBy('faktur_pembelian.grandtotal', $dir),
            ],
            fn (EloquentBuilder $q) => $q->orderByDesc('faktur_pembelian.tanggal_faktur')->orderByDesc('faktur_pembelian.id'),
        );
    }

    private function applyImportedDataTableSearch(EloquentBuilder $query, Request $request): void
    {
        $globalSearch = trim($request->input('search.value', ''));

        if ($globalSearch === '') {
            return;
        }

        $likeSearch = '%'.$globalSearch.'%';
        $normalizedDate = $this->normalizeDateSearchKeyword($globalSearch);

        $query->where(function (EloquentBuilder $searchQuery) use ($likeSearch, $normalizedDate) {
            $searchQuery
                ->where('nomer_faktur', 'like', $likeSearch)
                ->orWhere('tanggal_faktur', 'like', $likeSearch)
                ->orWhere('tanggal_jatuh_tempo', 'like', $likeSearch)
                ->when($normalizedDate !== null, function (EloquentBuilder $q) use ($normalizedDate) {
                    $q->orWhereDate('tanggal_faktur', $normalizedDate)
                        ->orWhereDate('tanggal_jatuh_tempo', $normalizedDate);
                })
                ->orWhereHas('supplier', fn (EloquentBuilder $supplierQuery) => $supplierQuery->where('nama_supplier', 'like', $likeSearch))
                ->orWhere('kode_bangsal', 'like', $likeSearch)
                ->orWhere('kategori_faktur', 'like', $likeSearch)
                ->orWhereRaw('CAST(grandtotal AS CHAR) like ?', [$likeSearch]);
        });
    }

    private function applyTagihanObatDataTableSearch(Builder $query, Request $request): void
    {
        $globalSearch = trim($request->input('search.value', ''));

        if ($globalSearch !== '') {
            $this->applyTagihanObatSearchTerm($query, $globalSearch);
        }

        foreach ($this->tagihanObatSearchableColumns() as $index => $column) {
            $columnSearch = trim((string) $request->input("columns.$index.search.value", ''));

            if ($columnSearch === '') {
                continue;
            }

            $this->applyTagihanObatColumnSearch($query, $column, $columnSearch);
        }
    }

    private function applyTagihanObatSearchTerm(Builder $query, string $searchValue): void
    {
        $likeSearch = '%'.$searchValue.'%';
        $normalizedDate = $this->normalizeDateSearchKeyword($searchValue);

        $query->where(function (Builder $searchQuery) use ($likeSearch, $normalizedDate) {
            $searchQuery
                ->where('p.no_faktur', 'like', $likeSearch)
                ->orWhere('p.no_order', 'like', $likeSearch)
                ->orWhere('p.tgl_faktur', 'like', $likeSearch)
                ->orWhere('p.tgl_pesan', 'like', $likeSearch)
                ->orWhere('p.tgl_tempo', 'like', $likeSearch)
                ->when($normalizedDate !== null, function (Builder $q) use ($normalizedDate) {
                    $q->orWhereDate('p.tgl_faktur', $normalizedDate)
                        ->orWhereDate('p.tgl_pesan', $normalizedDate)
                        ->orWhereDate('p.tgl_tempo', $normalizedDate);
                })
                ->orWhere('s.nama_suplier', 'like', $likeSearch)
                ->orWhere('p.kd_bangsal', 'like', $likeSearch)
                ->orWhere('p.status', 'like', $likeSearch)
                ->orWhereRaw('CAST(p.tagihan AS CHAR) like ?', [$likeSearch]);
        });
    }

    private function applyTagihanObatColumnSearch(Builder $query, string $column, string $searchValue): void
    {
        $likeSearch = '%'.$searchValue.'%';

        if ($column === 'tagihan') {
            $query->whereRaw('CAST(p.tagihan AS CHAR) like ?', [$likeSearch]);

            return;
        }

        if (in_array($column, ['p.tgl_faktur', 'p.tgl_pesan', 'p.tgl_tempo'], true)) {
            $this->applyDataTableDateFilter($query, $column, $searchValue);

            return;
        }

        $query->where($column, 'like', $likeSearch);
    }

    private function tagihanObatSearchableColumns(): array
    {
        return [
            1 => 'p.no_faktur',
            2 => 'p.no_order',
            3 => 'p.tgl_faktur',
            4 => 'p.tgl_pesan',
            5 => 'p.tgl_tempo',
            6 => 's.nama_suplier',
            7 => 'p.kd_bangsal',
            8 => 'p.status',
            9 => 'tagihan',
        ];
    }
}
