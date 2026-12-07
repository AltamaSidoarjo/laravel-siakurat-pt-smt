<?php

namespace App\Http\Controllers\Pendapatan;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Concerns\AppliesDataTableSorting;
use App\Http\Controllers\Concerns\FormatsDataTableDates;
use App\Http\Controllers\Concerns\StreamsCsvExport;
use App\Http\Requests\Pendapatan\StorePenerimaanPendapatanRequest;
use App\Http\Requests\Pendapatan\UpdatePenerimaanPendapatanRequest;
use App\Models\PenerimaanPenjualan;
use App\Services\Pendapatan\PenerimaanPendapatanService;
use App\Services\PreferensiPerusahaanService;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Yajra\DataTables\Facades\DataTables;

class PenerimaanPendapatanController extends Controller
{
    use AppliesDataTableSorting;
    use FormatsDataTableDates;
    use StreamsCsvExport;
    public function __construct(
        private readonly PenerimaanPendapatanService $penerimaanPendapatanService,
        private readonly PreferensiPerusahaanService $preferensiPerusahaanService,
    ) {
    }

    public function index(Request $request): View
    {
        [$startDate, $endDate] = $this->resolveDateRange($request);

        return view('pendapatan.penerimaan.index', [
            'page' => 'app',
            'startDate' => $startDate,
            'endDate' => $endDate,
        ]);
    }

    public function loadData(Request $request): JsonResponse
    {
        [$startDate, $endDate] = $this->resolveDateRange($request);
        $query = $this->penerimaanPendapatanService->getIndexQuery($startDate, $endDate);

        return DataTables::eloquent($query)
            ->editColumn('tanggal', fn (PenerimaanPenjualan $item) => $this->formatDataTableDate($item->tanggal))
            ->filterColumn('tanggal', fn (Builder $query, string $keyword) => $this->applyDataTableDateFilter($query, 'penerimaan_penjualan.tanggal', $keyword))
            ->order(fn (Builder $query) => $this->applyDataTableOrder($query, $request))
            ->addColumn('pelanggan_display', fn (PenerimaanPenjualan $item) => trim(($item->pelanggan?->kode_pelanggan ?? '').' - '.($item->pelanggan?->nama_pelanggan ?? '')))
            ->addColumn('akun_bank_display', fn (PenerimaanPenjualan $item) => trim(($item->akunBank?->kode ?? '').' - '.($item->akunBank?->nama ?? '')))
            ->addColumn('jumlah_pembayaran_display', fn (PenerimaanPenjualan $item) => number_format((float) $item->jumlah_pembayaran, 0, ',', '.'))
            ->addColumn('nomer_link', fn (PenerimaanPenjualan $item) => route('pendapatan.penerimaan.edit', $item))
            ->toJson();
    }

    public function exportCsv(Request $request): StreamedResponse
    {
        $data = $request->validate(['startDate' => ['required', 'date_format:Y-m-d'], 'endDate' => ['required', 'date_format:Y-m-d', 'after_or_equal:startDate']]);
        return $this->streamCsvExport($request, $this->penerimaanPendapatanService->getIndexQuery($data['startDate'], $data['endDate']), 'penerimaan-pendapatan', ['Nomor', 'Tanggal', 'Penjamin', 'Akun Bank', 'Jumlah Pembayaran', 'Keterangan'], fn (PenerimaanPenjualan $item) => [(string) $item->nomer, optional($item->tanggal)->format('Y-m-d'), trim(($item->pelanggan?->kode_pelanggan ?? '').' - '.($item->pelanggan?->nama_pelanggan ?? '')), trim(($item->akunBank?->kode ?? '').' - '.($item->akunBank?->nama ?? '')), $this->csvNumber($item->jumlah_pembayaran), (string) $item->keterangan]);
    }

    private function applyDataTableOrder(Builder $query, Request $request): void
    {
        $sortPelanggan = function (Builder $q, string $dir): void {
            $this->joinSortRelation($q, 'penerimaan_penjualan', 'pelanggan as sort_pelanggan', 'penerimaan_penjualan.pelanggan_id', 'sort_pelanggan.id');
            $q->orderBy('sort_pelanggan.nama_pelanggan', $dir)->orderBy('sort_pelanggan.kode_pelanggan', $dir);
        };

        $sortAkunBank = function (Builder $q, string $dir): void {
            $this->joinSortRelation($q, 'penerimaan_penjualan', 'coa as sort_akun_bank', 'penerimaan_penjualan.akun_bank_id', 'sort_akun_bank.id');
            $q->orderBy('sort_akun_bank.nama', $dir)->orderBy('sort_akun_bank.kode', $dir);
        };

        $this->applyDataTableSorting(
            $query,
            $request,
            [
                'nomer' => fn (Builder $q, string $dir) => $q->orderBy('penerimaan_penjualan.nomer', $dir),
                'tanggal' => fn (Builder $q, string $dir) => $q->orderBy('penerimaan_penjualan.tanggal', $dir)->orderBy('penerimaan_penjualan.id', $dir),
                'pelanggan.nama_pelanggan' => $sortPelanggan,
                'pelanggan_display' => $sortPelanggan,
                'akunBank.nama' => $sortAkunBank,
                'akun_bank_display' => $sortAkunBank,
                'jumlah_pembayaran' => fn (Builder $q, string $dir) => $q->orderBy('penerimaan_penjualan.jumlah_pembayaran', $dir),
                'jumlah_pembayaran_display' => fn (Builder $q, string $dir) => $q->orderBy('penerimaan_penjualan.jumlah_pembayaran', $dir),
                'keterangan' => fn (Builder $q, string $dir) => $q->orderBy('penerimaan_penjualan.keterangan', $dir),
            ],
            fn (Builder $q) => $q->orderByDesc('penerimaan_penjualan.tanggal')->orderByDesc('penerimaan_penjualan.id'),
        );
    }

    private function resolveDateRange(Request $request): array
    {
        return [$request->string('startDate')->toString() ?: now()->startOfMonth()->toDateString(), $request->string('endDate')->toString() ?: now()->toDateString()];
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
