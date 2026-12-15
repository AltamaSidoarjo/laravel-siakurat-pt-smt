<?php

namespace App\Http\Controllers\Pendapatan;

use App\Http\Controllers\Concerns\StreamsCsvExport;
use App\Http\Controllers\Controller;
use App\Http\Requests\Pendapatan\PenerimaanPendapatanFilterRequest;
use App\Http\Requests\Pendapatan\StorePenerimaanPendapatanRequest;
use App\Http\Requests\Pendapatan\UpdatePenerimaanPendapatanRequest;
use App\Models\PenerimaanPenjualan;
use App\Services\Pendapatan\PenerimaanPendapatanRekapExportService;
use App\Services\Pendapatan\PenerimaanPendapatanService;
use App\Services\PreferensiPerusahaanService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Yajra\DataTables\Facades\DataTables;

class PenerimaanPendapatanController extends Controller
{
    use StreamsCsvExport;

    public function __construct(
        private readonly PenerimaanPendapatanService $penerimaanPendapatanService,
        private readonly PenerimaanPendapatanRekapExportService $rekapExportService,
        private readonly PreferensiPerusahaanService $preferensiPerusahaanService,
    ) {
    }

    public function index(PenerimaanPendapatanFilterRequest $request): View
    {
        [$startDate, $endDate] = $this->resolveDateRange($request);
        $pelangganIds = $request->pelangganIds();
        $akunBankIds = $request->akunBankIds();

        return view('pendapatan.penerimaan.index', [
            'page' => 'app',
            'startDate' => $startDate,
            'endDate' => $endDate,
            'pelangganIds' => $pelangganIds,
            'akunBankIds' => $akunBankIds,
            'pelangganOptions' => $this->penerimaanPendapatanService->getFilterPelangganOptions(),
            'akunBankOptions' => $this->penerimaanPendapatanService->getFilterAkunBankOptions(),
        ]);
    }

    public function loadData(PenerimaanPendapatanFilterRequest $request): JsonResponse
    {
        [$startDate, $endDate] = $this->resolveDateRange($request);
        $query = $this->penerimaanPendapatanService->getIndexQuery(
            startDate: $startDate,
            endDate: $endDate,
            pelangganIds: $request->pelangganIds(),
            akunBankIds: $request->akunBankIds(),
        );

        return DataTables::eloquent($query)
            ->editColumn('tanggal', fn (PenerimaanPenjualan $item) => optional($item->tanggal)->format('Y-m-d'))
            ->addColumn('pelanggan_display', fn (PenerimaanPenjualan $item) => trim(($item->pelanggan?->kode_pelanggan ?? '').' - '.($item->pelanggan?->nama_pelanggan ?? '')))
            ->addColumn('akun_bank_display', fn (PenerimaanPenjualan $item) => trim(($item->akunBank?->kode ?? '').' - '.($item->akunBank?->nama ?? '')))
            ->addColumn('jumlah_pembayaran_display', fn (PenerimaanPenjualan $item) => number_format((float) $item->jumlah_pembayaran, 0, ',', '.'))
            ->addColumn('nomer_link', fn (PenerimaanPenjualan $item) => route('pendapatan.penerimaan.edit', $item))
            ->toJson();
    }

    public function exportCsv(PenerimaanPendapatanFilterRequest $request): StreamedResponse
    {
        $data = $request->validated();

        return $this->streamCsvExport(
            $request,
            $this->penerimaanPendapatanService->getIndexQuery(
                startDate: $data['startDate'],
                endDate: $data['endDate'],
                pelangganIds: $request->pelangganIds(),
                akunBankIds: $request->akunBankIds(),
            ),
            'penerimaan-pendapatan',
            ['Nomor', 'Tanggal', 'Penjamin', 'Akun Bank', 'Jumlah Pembayaran', 'Keterangan'],
            fn (PenerimaanPenjualan $item) => [
                (string) $item->nomer,
                optional($item->tanggal)->format('Y-m-d'),
                trim(($item->pelanggan?->kode_pelanggan ?? '').' - '.($item->pelanggan?->nama_pelanggan ?? '')),
                trim(($item->akunBank?->kode ?? '').' - '.($item->akunBank?->nama ?? '')),
                $this->csvNumber($item->jumlah_pembayaran),
                (string) $item->keterangan,
            ],
        );
    }

    public function rekap(PenerimaanPendapatanFilterRequest $request): View
    {
        [$startDate, $endDate] = $this->resolveDateRange($request);
        $pelangganIds = $request->pelangganIds();
        $akunBankIds = $request->akunBankIds();
        $search = $request->searchKeyword();

        $rekap = $this->penerimaanPendapatanService->getRekapRows(
            startDate: $startDate,
            endDate: $endDate,
            pelangganIds: $pelangganIds,
            akunBankIds: $akunBankIds,
            search: $search,
        );

        $user = auth()->user();

        return view('pendapatan.penerimaan.rekap', [
            'page' => 'app',
            'startDate' => $startDate,
            'endDate' => $endDate,
            'pelangganIds' => $pelangganIds,
            'akunBankIds' => $akunBankIds,
            'search' => $search,
            'pelangganOptions' => $this->penerimaanPendapatanService->getFilterPelangganOptions(),
            'akunBankOptions' => $this->penerimaanPendapatanService->getFilterAkunBankOptions(),
            'items' => $rekap['items'],
            'autoExpandIds' => $rekap['autoExpandIds'],
            'canUpdatePenerimaan' => $user?->hasModuleAccess('pendapatan.penerimaan', 'update') ?? false,
            'canViewInvoice' => $user?->hasModuleAccess('pendapatan.invoice', 'view') ?? false,
        ]);
    }

    public function rekapRincian(PenerimaanPenjualan $penerimaanPenjualan): JsonResponse
    {
        $canViewInvoice = auth()->user()?->hasModuleAccess('pendapatan.invoice', 'view') ?? false;

        return response()->json([
            'data' => $this->penerimaanPendapatanService->getRekapRincianPayload(
                $penerimaanPenjualan,
                $canViewInvoice,
            ),
        ]);
    }

    public function rekapRincianBulk(PenerimaanPendapatanFilterRequest $request): JsonResponse
    {
        [$startDate, $endDate] = $this->resolveDateRange($request);
        $canViewInvoice = auth()->user()?->hasModuleAccess('pendapatan.invoice', 'view') ?? false;

        return response()->json([
            'data' => $this->penerimaanPendapatanService->getRekapRincianBulkPayload(
                startDate: $startDate,
                endDate: $endDate,
                pelangganIds: $request->pelangganIds(),
                akunBankIds: $request->akunBankIds(),
                search: $request->searchKeyword(),
                canViewInvoice: $canViewInvoice,
            ),
        ]);
    }

    public function exportRekapExcel(PenerimaanPendapatanFilterRequest $request): BinaryFileResponse
    {
        $data = $request->validated();

        $file = $this->rekapExportService->exportExcel(
            startDate: $data['startDate'],
            endDate: $data['endDate'],
            pelangganIds: $request->pelangganIds(),
            akunBankIds: $request->akunBankIds(),
        );

        return response()
            ->download(
                $file['output_path'],
                $file['download_name'],
                ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'],
            )
            ->deleteFileAfterSend(true);
    }

    private function resolveDateRange(PenerimaanPendapatanFilterRequest $request): array
    {
        $data = $request->validated();

        return [
            $data['startDate'] ?? now()->startOfMonth()->toDateString(),
            $data['endDate'] ?? now()->toDateString(),
        ];
    }

    public function create(): View
    {
        return view('pendapatan.penerimaan.create', [
            'page' => 'app',
            'coaOptions' => $this->penerimaanPendapatanService->getCoaOptions(),
            'pelangganOptions' => $this->penerimaanPendapatanService->getPelangganOptions(),
        ]);
    }

    public function store(StorePenerimaanPendapatanRequest $request): RedirectResponse
    {
        $actor = auth()->user()?->name ?? auth()->user()?->email ?? 'system';
        $penerimaanPenjualan = DB::transaction(fn () => $this->penerimaanPendapatanService->create($request->validated(), $actor));

        if ($request->input('submit_action') === 'save-print') {
            return redirect()->route('pendapatan.penerimaan.print', $penerimaanPenjualan);
        }

        return redirect()
            ->route('pendapatan.penerimaan.index')
            ->with('success', 'Data berhasil dibuat. Nomer: '.$penerimaanPenjualan->nomer);
    }

    public function edit(PenerimaanPenjualan $penerimaanPenjualan): View
    {
        return view('pendapatan.penerimaan.edit', [
            'page' => 'app',
            'penerimaanPendapatan' => $penerimaanPenjualan->load(['pelanggan', 'akunBank', 'akunPiutang', 'akunSelisihTarif', 'rincian.fakturPenjualan']),
            'coaOptions' => $this->penerimaanPendapatanService->getCoaOptions(),
        ]);
    }

    public function update(UpdatePenerimaanPendapatanRequest $request, PenerimaanPenjualan $penerimaanPenjualan): RedirectResponse
    {
        $actor = auth()->user()?->name ?? auth()->user()?->email ?? 'system';
        $updated = DB::transaction(fn () => $this->penerimaanPendapatanService->update($penerimaanPenjualan, $request->validated(), $actor));

        if ($request->input('submit_action') === 'save-print') {
            return redirect()->route('pendapatan.penerimaan.print', $updated);
        }

        return redirect()
            ->route('pendapatan.penerimaan.index')
            ->with('success', 'Data berhasil diperbarui. Nomer: '.$updated->nomer);
    }

    public function destroy(PenerimaanPenjualan $penerimaanPenjualan): RedirectResponse
    {
        $nomer = $penerimaanPenjualan->nomer;

        DB::transaction(fn () => $this->penerimaanPendapatanService->delete($penerimaanPenjualan));

        return redirect()
            ->route('pendapatan.penerimaan.index')
            ->with('success', 'Data berhasil dihapus. Nomer: '.$nomer);
    }

    public function print(PenerimaanPenjualan $penerimaanPenjualan): View
    {
        $printIdentity = $this->preferensiPerusahaanService->getPrintIdentity();

        return view('pendapatan.penerimaan.print', [
            'page' => 'app',
            'penerimaanPendapatan' => $penerimaanPenjualan->load(['pelanggan', 'akunBank', 'akunPiutang', 'akunSelisihTarif', 'rincian.fakturPenjualan']),
            'namaRumahSakit' => $printIdentity['namaRumahSakit'],
            'printedAt' => Carbon::now(),
            'namaPetugas' => auth()->user()?->name ?? '(Nama Petugas)',
            'ttdDirektur' => $printIdentity['ttdDirektur'],
            'ttdKabag' => $printIdentity['ttdKabag'],
        ]);
    }

    public function apiGetInvByPelanggan(Request $request): JsonResponse
    {
        $pelangganId = (int) $request->integer('id');
        $pelanggan = $this->penerimaanPendapatanService->getPelangganOptions()
            ->firstWhere('id', $pelangganId);

        if (! $pelanggan) {
            abort(404);
        }

        $fakturs = $this->penerimaanPendapatanService->getAvailableInvoicesByPelanggan($pelangganId);

        return response()->json([
            'data' => [
                'pelanggan' => [
                    'id' => $pelanggan->id,
                    'nama_pelanggan' => $pelanggan->nama_pelanggan,
                    'kode_pelanggan' => $pelanggan->kode_pelanggan,
                    'faktur_penjualans' => $fakturs->map(fn ($item) => [
                        'id' => $item->id,
                        'nomor_faktur' => $item->nomor_faktur,
                        'tanggal_faktur' => optional($item->tanggal_faktur)->format('Y-m-d'),
                        'grandtotal' => (float) $item->grandtotal,
                        'sudah_terbayar' => (float) $item->sudah_terbayar,
                        'nama_pasien' => $item->nama_pasien,
                        'nomer_rekam_medis' => $item->nomer_rekam_medis,
                    ])->values(),
                ],
            ],
        ]);
    }
}
