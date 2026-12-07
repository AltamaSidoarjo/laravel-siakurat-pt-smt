<?php

namespace App\Http\Controllers\Bridging;

use App\Http\Controllers\Concerns\AppliesDataTableSorting;
use App\Http\Controllers\Concerns\FormatsDataTableDates;
use App\Http\Controllers\Controller;
use App\Http\Requests\Bridging\BulkDeletePendapatanObatRequest;
use App\Http\Requests\Bridging\ImportPendapatanObatRequest;
use App\Models\SimrsImportPendapatanJualObat;
use App\Services\Bridging\BridgingPendapatanObatService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Yajra\DataTables\Facades\DataTables;

class BridgingPendapatanObatController extends Controller
{
    use AppliesDataTableSorting;
    use FormatsDataTableDates;

    public function __construct(
        private readonly BridgingPendapatanObatService $bridgingPendapatanObatService,
    ) {
    }

    public function index(Request $request): View
    {
        [$startDate, $endDate] = $this->resolveDateRange($request);

        return view('bridging.pendapatan-obat.index', [
            'page' => 'app',
            'startDate' => $startDate,
            'endDate' => $endDate,
            'results' => session('bridging_pendapatan_obat_results', []),
            'message' => session('bridging_pendapatan_obat_message'),
        ]);
    }

    public function loadImportedData(Request $request): JsonResponse
    {
        [$startDate, $endDate] = $this->resolveDateRange($request);

        $baseQuery = $this->bridgingPendapatanObatService->getQueryDataImport($startDate, $endDate);

        $grandTotalQuery = clone $baseQuery;
        $this->applyDataTableSearch($grandTotalQuery, $request);

        return DataTables::eloquent($baseQuery)
            ->filter(function (Builder $query) use ($request) {
                $this->applyDataTableSearch($query, $request);
            }, false)
            ->order(fn (Builder $query) => $this->applyDataTableOrder($query, $request))
            ->addColumn('checkbox', fn (SimrsImportPendapatanJualObat $item) => $item->nomer_transaksi)
            ->addColumn('tanggal_display', fn (SimrsImportPendapatanJualObat $item) => $this->formatDataTableDate($item->tanggal))
            ->addColumn('grandtotal_display', fn (SimrsImportPendapatanJualObat $item) => number_format((float) $item->grandtotal, 0, ',', '.'))
            ->with('grandTotal', fn () => (float) $grandTotalQuery->sum('grandtotal'))
            ->toJson();
    }

    public function tarikTagihan(Request $request): View
    {
        [$startDate, $endDate] = $this->resolveDateRange($request);

        return view('bridging.pendapatan-obat.tarik-tagihan', [
            'page' => 'app',
            'startDate' => $startDate,
            'endDate' => $endDate,
        ]);
    }

    public function loadTagihanSimrs(Request $request): JsonResponse
    {
        [$startDate, $endDate] = $this->resolveDateRange($request);

        return DataTables::collection(
            $this->bridgingPendapatanObatService->getKandidatTagihanSimrs($startDate, $endDate)
        )->toJson();
    }

    public function processImport(ImportPendapatanObatRequest $request): RedirectResponse
    {
        $results = $this->bridgingPendapatanObatService->imporBanyak(
            $request->validated('selectedNoTransaksi'),
            $request->validated('jenisProses'),
            auth()->user()?->name ?? auth()->user()?->email ?? 'system',
        );

        return redirect()
            ->route('bridging.pendapatan-obat.index')
            ->with('bridging_pendapatan_obat_results', $results)
            ->with('bridging_pendapatan_obat_message', 'Proses import selesai.');
    }

    public function destroyBulk(BulkDeletePendapatanObatRequest $request): RedirectResponse
    {
        $results = $this->bridgingPendapatanObatService->hapusBanyak(
            $request->validated('selectedNoTransaksi'),
            auth()->user()?->name ?? auth()->user()?->email ?? 'system',
        );

        return redirect()
            ->route('bridging.pendapatan-obat.index')
            ->with('bridging_pendapatan_obat_results', $results)
            ->with('bridging_pendapatan_obat_message', 'Proses hapus selesai.');
    }

    private function resolveDateRange(Request $request): array
    {
        $startDate = $request->date('startDate')?->format('Y-m-d') ?? now()->startOfMonth()->format('Y-m-d');
        $endDate = $request->date('endDate')?->format('Y-m-d') ?? now()->format('Y-m-d');

        return [$startDate, $endDate];
    }

    private function applyDataTableOrder(Builder $query, Request $request): void
    {
        $this->applyDataTableSorting(
            $query,
            $request,
            [
                'nomer_transaksi' => fn (Builder $q, string $dir) => $q->orderBy('simrs_import_pendapatan_jual_obat.nomer_transaksi', $dir),
                'tanggal' => fn (Builder $q, string $dir) => $q->orderBy('simrs_import_pendapatan_jual_obat.tanggal', $dir)->orderBy('simrs_import_pendapatan_jual_obat.id', $dir),
                'tanggal_display' => fn (Builder $q, string $dir) => $q->orderBy('simrs_import_pendapatan_jual_obat.tanggal', $dir)->orderBy('simrs_import_pendapatan_jual_obat.id', $dir),
                'nama_pelanggan' => fn (Builder $q, string $dir) => $q->orderBy('simrs_import_pendapatan_jual_obat.nama_pelanggan', $dir),
                'jenis_jual' => fn (Builder $q, string $dir) => $q->orderBy('simrs_import_pendapatan_jual_obat.jenis_jual', $dir),
                'keterangan' => fn (Builder $q, string $dir) => $q->orderBy('simrs_import_pendapatan_jual_obat.keterangan', $dir),
                'grandtotal' => fn (Builder $q, string $dir) => $q->orderBy('simrs_import_pendapatan_jual_obat.grandtotal', $dir),
                'grandtotal_display' => fn (Builder $q, string $dir) => $q->orderBy('simrs_import_pendapatan_jual_obat.grandtotal', $dir),
            ],
            fn (Builder $q) => $q->orderByDesc('simrs_import_pendapatan_jual_obat.tanggal')->orderByDesc('simrs_import_pendapatan_jual_obat.id'),
        );
    }

    private function applyDataTableSearch(Builder $query, Request $request): void
    {
        $searchValue = trim($request->input('search.value', ''));

        if ($searchValue === '') {
            return;
        }

        $likeSearch = '%'.$searchValue.'%';
        $normalizedDate = $this->normalizeDateSearchKeyword($searchValue);

        $query->where(function (Builder $searchQuery) use ($likeSearch, $normalizedDate) {
            $searchQuery
                ->where('nomer_transaksi', 'like', $likeSearch)
                ->orWhere('tanggal', 'like', $likeSearch)
                ->when($normalizedDate !== null, fn (Builder $q) => $q->orWhereDate('tanggal', $normalizedDate))
                ->orWhere('nama_pelanggan', 'like', $likeSearch)
                ->orWhere('jenis_jual', 'like', $likeSearch)
                ->orWhere('keterangan', 'like', $likeSearch)
                ->orWhereRaw('CAST(grandtotal AS CHAR) like ?', [$likeSearch]);
        });
    }
}
