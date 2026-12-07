<?php

namespace App\Http\Controllers\Laporan;

use App\Exceptions\BillingApiException;
use App\Http\Controllers\Concerns\FormatsDataTableDates;
use App\Http\Controllers\Controller;
use App\Http\Requests\Laporan\BukuPembantuPiutangMutasiRequest;
use App\Http\Requests\Laporan\BukuPembantuPiutangRequest;
use App\Services\Bridging\BillingPendapatanApiService;
use App\Services\Laporan\LaporanPendapatanService;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Yajra\DataTables\Facades\DataTables;

class LaporanPendapatanController extends Controller
{
    use FormatsDataTableDates;
    public function __construct(
        private readonly LaporanPendapatanService $laporanPendapatanService,
        private readonly BillingPendapatanApiService $billingPendapatanApiService,
    ) {}

    public function index(): View
    {
        return view('laporan.pendapatan.index', [
            'page' => 'app',
        ]);
    }

    public function kunjungan(Request $request): View
    {
        [$startDate, $endDate] = $this->resolveDateRange($request);

        return view('laporan.pendapatan.kunjungan', [
            'page' => 'app',
            'startDate' => $startDate,
            'endDate' => $endDate,
            'poli' => $this->normalizeMultiSelectFilter($request->input('poli')),
            'penjamin' => $this->normalizeMultiSelectFilter($request->input('penjamin')),
            'poliOptions' => $this->laporanPendapatanService->getKunjunganPoliOptions(),
            'penjaminOptions' => $this->laporanPendapatanService->getKunjunganPenjaminOptions(),
        ]);
    }

    public function dokter(Request $request): View
    {
        [$startDate, $endDate] = $this->resolveDateRange($request);
        $poliOptions = collect();
        $penjaminOptions = collect();
        $apiOptionsError = null;

        try {
            $poliOptions = $this->billingPendapatanApiService->getSpesialisOptions();
            $penjaminOptions = $this->billingPendapatanApiService->getPenjaminOptions();
        } catch (BillingApiException $exception) {
            $apiOptionsError = $exception->getMessage();
        }

        return view('laporan.pendapatan.dokter', [
            'page' => 'app',
            'startDate' => $startDate,
            'endDate' => $endDate,
            'pelaksanaId' => $request->integer('pelaksanaId') ?: null,
            'poli' => $request->string('poli')->trim()->toString(),
            'penjamin' => $request->string('penjamin')->trim()->toString(),
            'pelaksanaOptions' => $this->laporanPendapatanService->getPelaksanaOptions(),
            'poliOptions' => $poliOptions,
            'penjaminOptions' => $penjaminOptions,
            'apiOptionsError' => $apiOptionsError,
        ]);
    }

    public function loadDokter(Request $request): JsonResponse
    {
        [$startDate, $endDate] = $this->resolveDateRange($request);
        $pelaksanaId = $request->integer('pelaksanaId') ?: null;
        $poli = $request->string('poli')->trim()->toString();
        $penjamin = $request->string('penjamin')->trim()->toString();
        $search = trim((string) $request->input('search.value', ''));

        $baseQuery = $this->laporanPendapatanService->getQueryPendapatanDokter(
            $startDate,
            $endDate,
            $pelaksanaId,
            $poli,
            $penjamin,
        );

        $summary = $this->laporanPendapatanService->getPendapatanDokterSummary(
            $startDate,
            $endDate,
            $pelaksanaId,
            $poli,
            $penjamin,
            $search,
        );

        return DataTables::query($baseQuery)
            ->filter(function (QueryBuilder $query) use ($search): void {
                $this->laporanPendapatanService->applyPendapatanDokterSearch($query, $search);
            }, false)
            ->editColumn('tanggal', fn (object $row) => $this->formatDataTableDate($row->tanggal))
            ->editColumn('jumlah_billing', fn (object $row) => (int) $row->jumlah_billing)
            ->editColumn('total_pendapatan', fn (object $row) => number_format((float) $row->total_pendapatan, 0, ',', '.'))
            ->with('totalBilling', $summary['totalBilling'])
            ->with('grandTotal', $summary['grandTotal'])
            ->toJson();
    }

    public function exportDokterPdf(Request $request): Response
    {
        $validated = $request->validate([
            'startDate' => ['required', 'date_format:Y-m-d'],
            'endDate' => ['required', 'date_format:Y-m-d', 'after_or_equal:startDate'],
            'pelaksanaId' => ['nullable', 'integer', 'exists:pelaksana,id'],
            'poli' => ['nullable', 'string', 'max:255'],
            'penjamin' => ['nullable', 'string', 'max:255'],
        ]);

        $fileName = sprintf(
            'pendapatan-dokter-%s-%s.pdf',
            str_replace('-', '', $validated['startDate']),
            str_replace('-', '', $validated['endDate'])
        );

        $pdf = $this->laporanPendapatanService->renderPendapatanDokterPdf(
            $validated['startDate'],
            $validated['endDate'],
            isset($validated['pelaksanaId']) ? (int) $validated['pelaksanaId'] : null,
            trim((string) ($validated['poli'] ?? '')),
            trim((string) ($validated['penjamin'] ?? '')),
        );

        return response($pdf, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.$fileName.'"',
        ]);
    }

    public function exportDokterExcel(Request $request): StreamedResponse
    {
        $validated = $request->validate([
            'startDate' => ['required', 'date_format:Y-m-d'],
            'endDate' => ['required', 'date_format:Y-m-d', 'after_or_equal:startDate'],
            'pelaksanaId' => ['nullable', 'integer', 'exists:pelaksana,id'],
            'poli' => ['nullable', 'string', 'max:255'],
            'penjamin' => ['nullable', 'string', 'max:255'],
        ]);

        $fileName = sprintf(
            'pendapatan-dokter-%s-%s.xlsx',
            str_replace('-', '', $validated['startDate']),
            str_replace('-', '', $validated['endDate'])
        );

        return response()->streamDownload(
            fn () => $this->laporanPendapatanService->streamPendapatanDokterExcel(
                $validated['startDate'],
                $validated['endDate'],
                isset($validated['pelaksanaId']) ? (int) $validated['pelaksanaId'] : null,
                trim((string) ($validated['poli'] ?? '')),
                trim((string) ($validated['penjamin'] ?? '')),
            ),
            $fileName,
            ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'],
        );
    }

    public function aktivitasDokter(Request $request): View
    {
        [$startDate, $endDate] = $this->resolveDateRange($request);
        $pelaksanaId = $request->integer('pelaksanaId') ?: null;

        $reportData = $this->laporanPendapatanService->getAktivitasDokterData(
            $startDate,
            $endDate,
            $pelaksanaId
        );

        return view('laporan.pendapatan.aktivitas-dokter', [
            'page' => 'app',
            'startDate' => $startDate,
            'endDate' => $endDate,
            'pelaksanaId' => $pelaksanaId,
            'pelaksanaOptions' => $this->laporanPendapatanService->getPelaksanaOptions(),
            'reportData' => $reportData,
        ]);
    }

    public function exportAktivitasDokterPdf(Request $request): Response
    {
        $validated = $request->validate([
            'startDate' => ['required', 'date_format:Y-m-d'],
            'endDate' => ['required', 'date_format:Y-m-d', 'after_or_equal:startDate'],
            'pelaksanaId' => ['nullable', 'integer', 'exists:pelaksana,id'],
        ]);

        $fileName = sprintf(
            'aktivitas-dokter-%s-%s.pdf',
            str_replace('-', '', $validated['startDate']),
            str_replace('-', '', $validated['endDate'])
        );

        $pdf = $this->laporanPendapatanService->renderAktivitasDokterPdf(
            $validated['startDate'],
            $validated['endDate'],
            isset($validated['pelaksanaId']) ? (int) $validated['pelaksanaId'] : null
        );

        return response($pdf, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => sprintf('inline; filename="%s"', $fileName),
        ]);
    }

    public function exportAktivitasDokterExcel(Request $request): StreamedResponse
    {
        $validated = $request->validate([
            'startDate' => ['required', 'date_format:Y-m-d'],
            'endDate' => ['required', 'date_format:Y-m-d', 'after_or_equal:startDate'],
            'pelaksanaId' => ['nullable', 'integer', 'exists:pelaksana,id'],
        ]);

        $fileName = sprintf(
            'aktivitas-dokter-%s-%s.xlsx',
            str_replace('-', '', $validated['startDate']),
            str_replace('-', '', $validated['endDate'])
        );

        return response()->streamDownload(
            fn () => $this->laporanPendapatanService->streamAktivitasDokterExcel(
                $validated['startDate'],
                $validated['endDate'],
                isset($validated['pelaksanaId']) ? (int) $validated['pelaksanaId'] : null
            ),
            $fileName,
            ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet']
        );
    }

    public function rekonsiliasiDokter(Request $request): View
    {
        [$startDate, $endDate] = $this->resolveDateRange($request);
        $coaIds = $this->normalizeMultiSelectIntegerFilter($request->input('coaIds', $request->input('coaId')));
        $hanyaBerselisih = $request->has('filter_applied')
            ? $request->boolean('hanyaBerselisih')
            : true;

        $reportData = $this->laporanPendapatanService->getRekonsiliasiDokterData(
            $startDate,
            $endDate,
            $coaIds,
            $hanyaBerselisih
        );

        return view('laporan.pendapatan.rekonsiliasi-dokter', [
            'page' => 'app',
            'startDate' => $startDate,
            'endDate' => $endDate,
            'coaIds' => $coaIds,
            'hanyaBerselisih' => $hanyaBerselisih,
            'coaOptions' => $this->laporanPendapatanService->getCoaPendapatanOptions(),
            'reportData' => $reportData,
        ]);
    }

    public function loadRekonsiliasiDokterDetail(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'startDate' => ['required', 'date_format:Y-m-d'],
            'endDate' => ['required', 'date_format:Y-m-d', 'after_or_equal:startDate'],
            'coaId' => ['required', 'integer', 'exists:coa,id'],
        ]);

        $details = $this->laporanPendapatanService->getDetailTransaksiTanpaDokter(
            $validated['startDate'],
            $validated['endDate'],
            (int) $validated['coaId']
        );

        return response()->json([
            'success' => true,
            'data' => $details,
        ]);
    }

    public function exportRekonsiliasiDokterExcel(Request $request): StreamedResponse
    {
        $validated = $request->validate([
            'startDate' => ['required', 'date_format:Y-m-d'],
            'endDate' => ['required', 'date_format:Y-m-d', 'after_or_equal:startDate'],
            'coaIds' => ['nullable'],
            'coaId' => ['nullable'],
            'hanyaBerselisih' => ['nullable'],
        ]);

        $coaIds = $this->normalizeMultiSelectIntegerFilter($request->input('coaIds', $request->input('coaId')));
        $hanyaBerselisih = $request->has('filter_applied')
            ? $request->boolean('hanyaBerselisih')
            : true;

        $fileName = sprintf(
            'rekonsiliasi-pendapatan-dokter-%s-%s.xlsx',
            str_replace('-', '', $validated['startDate']),
            str_replace('-', '', $validated['endDate'])
        );

        return response()->streamDownload(
            fn () => $this->laporanPendapatanService->streamRekonsiliasiDokterExcel(
                $validated['startDate'],
                $validated['endDate'],
                $coaIds,
                $hanyaBerselisih
            ),
            $fileName,
            ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet']
        );
    }

    public function exportRekonsiliasiDokterCsv(Request $request): StreamedResponse
    {
        $validated = $request->validate([
            'startDate' => ['required', 'date_format:Y-m-d'],
            'endDate' => ['required', 'date_format:Y-m-d', 'after_or_equal:startDate'],
            'coaIds' => ['nullable'],
            'coaId' => ['nullable'],
            'hanyaBerselisih' => ['nullable'],
        ]);

        $coaIds = $this->normalizeMultiSelectIntegerFilter($request->input('coaIds', $request->input('coaId')));
        $hanyaBerselisih = $request->has('filter_applied')
            ? $request->boolean('hanyaBerselisih')
            : true;

        $fileName = sprintf(
            'rekonsiliasi-pendapatan-dokter-%s-%s.csv',
            str_replace('-', '', $validated['startDate']),
            str_replace('-', '', $validated['endDate'])
        );

        return response()->streamDownload(
            fn () => $this->laporanPendapatanService->streamRekonsiliasiDokterCsv(
                $validated['startDate'],
                $validated['endDate'],
                $coaIds,
                $hanyaBerselisih
            ),
            $fileName,
            ['Content-Type' => 'text/csv; charset=UTF-8']
        );
    }

    public function loadKunjungan(Request $request): JsonResponse
    {
        [$startDate, $endDate] = $this->resolveDateRange($request);
        $poli = $this->normalizeMultiSelectFilter($request->input('poli'));
        $penjamin = $this->normalizeMultiSelectFilter($request->input('penjamin'));

        $baseQuery = $this->laporanPendapatanService->getQueryKunjungan(
            startDate: $startDate,
            endDate: $endDate,
            poli: $poli,
            penjamin: $penjamin,
        );

        $grandTotalQuery = clone $baseQuery;
        $this->applyKunjunganDataTableSearch($grandTotalQuery, $request);

        return DataTables::eloquent($baseQuery)
            ->filter(function (Builder $query) use ($request) {
                $this->applyKunjunganDataTableSearch($query, $request);
            }, false)
            ->editColumn('tanggal_reg', fn ($row) => $this->formatDataTableDate($row->tanggal_reg))
            ->editColumn('total_tagihan', fn ($row) => number_format((float) $row->total_tagihan, 0, ',', '.'))
            ->with('grandTotal', fn () => (float) $grandTotalQuery->sum('total_tagihan'))
            ->toJson();
    }

    public function exportKunjunganCsv(Request $request): StreamedResponse
    {
        $request->merge([
            'poli' => $this->normalizeMultiSelectFilter($request->input('poli')),
            'penjamin' => $this->normalizeMultiSelectFilter($request->input('penjamin')),
        ]);

        $validated = $request->validate([
            'startDate' => ['required', 'date_format:Y-m-d'],
            'endDate' => ['required', 'date_format:Y-m-d', 'after_or_equal:startDate'],
            'poli' => ['array'],
            'poli.*' => ['string', 'max:255'],
            'penjamin' => ['array'],
            'penjamin.*' => ['string', 'max:255'],
        ]);

        $fileName = sprintf(
            'pendapatan-kunjungan-%s-%s.csv',
            str_replace('-', '', $validated['startDate']),
            str_replace('-', '', $validated['endDate'])
        );

        return response()->streamDownload(
            fn () => $this->laporanPendapatanService->streamKunjunganCsv(
                startDate: $validated['startDate'],
                endDate: $validated['endDate'],
                poli: $validated['poli'],
                penjamin: $validated['penjamin'],
            ),
            $fileName,
            [
                'Content-Type' => 'text/csv; charset=UTF-8',
            ]
        );
    }

    public function penjualanObat(Request $request): View
    {
        [$startDate, $endDate] = $this->resolveDateRange($request);

        return view('laporan.pendapatan.penjualan-obat', [
            'page' => 'app',
            'startDate' => $startDate,
            'endDate' => $endDate,
        ]);
    }

    public function loadPenjualanObat(Request $request): JsonResponse
    {
        [$startDate, $endDate] = $this->resolveDateRange($request);

        $baseQuery = $this->laporanPendapatanService->getQueryPenjualanObat(
            startDate: $startDate,
            endDate: $endDate,
        );

        $grandTotalQuery = clone $baseQuery;
        $this->applyPenjualanObatDataTableSearch($grandTotalQuery, $request);

        return DataTables::eloquent($baseQuery)
            ->filter(function (Builder $query) use ($request) {
                $this->applyPenjualanObatDataTableSearch($query, $request);
            }, false)
            ->editColumn('tanggal', fn ($row) => $this->formatDataTableDate($row->tanggal))
            ->editColumn('ongkir', fn ($row) => number_format((float) $row->ongkir, 0, ',', '.'))
            ->editColumn('ppn', fn ($row) => number_format((float) $row->ppn, 0, ',', '.'))
            ->editColumn('grandtotal', fn ($row) => number_format((float) $row->grandtotal, 0, ',', '.'))
            ->with('grandTotal', fn () => (float) $grandTotalQuery->sum('grandtotal'))
            ->toJson();
    }

    public function exportPenjualanObatCsv(Request $request): StreamedResponse
    {
        $validated = $request->validate([
            'startDate' => ['required', 'date_format:Y-m-d'],
            'endDate' => ['required', 'date_format:Y-m-d', 'after_or_equal:startDate'],
        ]);

        $fileName = sprintf(
            'pendapatan-penjualan-obat-%s-%s.csv',
            str_replace('-', '', $validated['startDate']),
            str_replace('-', '', $validated['endDate'])
        );

        return response()->streamDownload(
            fn () => $this->laporanPendapatanService->streamPenjualanObatCsv(
                startDate: $validated['startDate'],
                endDate: $validated['endDate'],
            ),
            $fileName,
            [
                'Content-Type' => 'text/csv; charset=UTF-8',
            ]
        );
    }

    public function bukuPembantuPiutang(BukuPembantuPiutangRequest $request): View
    {
        [$reportDate, $pelangganIds] = $this->resolvePiutangReportFilters($request);
        $report = $this->laporanPendapatanService->getBukuPembantuPiutang(
            reportDate: $reportDate,
            pelangganIds: $pelangganIds,
        );

        return view('laporan.pendapatan.buku-pembantu-piutang', array_merge(
            $this->laporanPendapatanService->getIdentitasLaporan(),
            $report,
            [
                'page' => 'app',
                'reportDate' => $reportDate,
                'pelangganIds' => $pelangganIds,
                'pelangganOptions' => $this->laporanPendapatanService->getPelangganOptions(),
            ],
        ));
    }

    public function rangkumanBukuPembantuPiutang(BukuPembantuPiutangRequest $request): View
    {
        [$reportDate, $pelangganIds] = $this->resolvePiutangReportFilters($request);
        $report = $this->laporanPendapatanService->getRangkumanBukuPembantuPiutang(
            reportDate: $reportDate,
            pelangganIds: $pelangganIds,
        );

        return view('laporan.pendapatan.rangkuman-buku-pembantu-piutang', array_merge(
            $this->laporanPendapatanService->getIdentitasLaporan(),
            $report,
            [
                'page' => 'app',
                'reportDate' => $reportDate,
                'pelangganIds' => $pelangganIds,
                'pelangganOptions' => $this->laporanPendapatanService->getPelangganOptions(),
            ],
        ));
    }

    public function searchBukuPembantuPiutangPelanggan(Request $request): JsonResponse
    {
        $search = $request->string('q')->trim()->toString();
        $results = $this->laporanPendapatanService->searchPelangganPiutang($search)
            ->map(fn ($pelanggan) => [
                'id' => (string) $pelanggan->id,
                'text' => trim(sprintf('[%s] %s', $pelanggan->kode_pelanggan, $pelanggan->nama_pelanggan)),
            ])
            ->values();

        return response()->json(['results' => $results]);
    }

    public function searchBukuPembantuPiutangCoa(Request $request): JsonResponse
    {
        $search = $request->string('q')->trim()->toString();
        $results = $this->laporanPendapatanService->searchCoaPiutang($search)
            ->map(fn ($coa) => [
                'id' => (string) $coa->id,
                'text' => sprintf('[%s] %s', $coa->kode, $coa->nama),
            ])
            ->prepend([
                'id' => 'tanpa-akun',
                'text' => 'Tanpa akun piutang',
            ])
            ->values();

        return response()->json(['results' => $results]);
    }

    public function exportBukuPembantuPiutangCsv(BukuPembantuPiutangRequest $request): StreamedResponse
    {
        [$reportDate, $pelangganIds] = $this->resolvePiutangReportFilters($request);
        $report = $this->laporanPendapatanService->getBukuPembantuPiutang(
            reportDate: $reportDate,
            pelangganIds: $pelangganIds,
        );
        $fileName = sprintf(
            'rincian-buku-pembantu-piutang-%s.csv',
            str_replace('-', '', $reportDate),
        );

        return response()->streamDownload(
            fn () => $this->laporanPendapatanService->streamBukuPembantuPiutangCsv($report),
            $fileName,
            ['Content-Type' => 'text/csv; charset=UTF-8'],
        );
    }

    public function exportRangkumanBukuPembantuPiutangCsv(BukuPembantuPiutangRequest $request): StreamedResponse
    {
        [$reportDate, $pelangganIds] = $this->resolvePiutangReportFilters($request);
        $report = $this->laporanPendapatanService->getRangkumanBukuPembantuPiutang(
            reportDate: $reportDate,
            pelangganIds: $pelangganIds,
        );
        $fileName = sprintf(
            'rangkuman-buku-pembantu-piutang-%s.csv',
            str_replace('-', '', $reportDate),
        );

        return response()->streamDownload(
            fn () => $this->laporanPendapatanService->streamRangkumanBukuPembantuPiutangCsv($report),
            $fileName,
            ['Content-Type' => 'text/csv; charset=UTF-8'],
        );
    }

    public function bukuPembantuPiutangMutasi(BukuPembantuPiutangMutasiRequest $request): View
    {
        $data = $request->validated();
        $startDate = $data['startDate'] ?? now()->startOfMonth()->format('Y-m-d');
        $endDate = $data['endDate'] ?? now()->format('Y-m-d');
        $pelangganIds = collect($data['pelangganIds'] ?? [])
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->all();
        $statusSaldo = $data['statusSaldo'] ?? 'semua';

        $report = $this->laporanPendapatanService->getBukuPembantuPiutangMutasi(
            startDate: $startDate,
            endDate: $endDate,
            pelangganIds: $pelangganIds,
            statusSaldo: $statusSaldo,
        );

        return view('laporan.pendapatan.buku-pembantu-piutang-mutasi', array_merge(
            $this->laporanPendapatanService->getIdentitasLaporan(),
            $report,
            [
                'page' => 'app',
                'startDate' => $startDate,
                'endDate' => $endDate,
                'pelangganIds' => $pelangganIds,
                'pelangganOptions' => $this->laporanPendapatanService->getPelangganOptions(),
                'statusSaldo' => $statusSaldo,
                'hasSelection' => $pelangganIds !== [],
            ],
        ));
    }

    public function exportBukuPembantuPiutangMutasiCsv(BukuPembantuPiutangMutasiRequest $request): StreamedResponse
    {
        $data = $request->validated();
        $pelangganIds = collect($data['pelangganIds'])
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->all();

        $report = $this->laporanPendapatanService->getBukuPembantuPiutangMutasi(
            startDate: $data['startDate'],
            endDate: $data['endDate'],
            pelangganIds: $pelangganIds,
            statusSaldo: $data['statusSaldo'] ?? 'semua',
        );
        $fileName = sprintf(
            'buku-pembantu-piutang-mutasi-%s-%s.csv',
            str_replace('-', '', $data['startDate']),
            str_replace('-', '', $data['endDate']),
        );

        return response()->streamDownload(
            fn () => $this->laporanPendapatanService->streamBukuPembantuPiutangMutasiCsv($report),
            $fileName,
            ['Content-Type' => 'text/csv; charset=UTF-8'],
        );
    }

    private function resolvePiutangReportFilters(BukuPembantuPiutangRequest $request): array
    {
        $data = $request->validated();
        $reportDate = $data['reportDate'] ?? now()->format('Y-m-d');
        $pelangganIds = collect($data['pelangganIds'] ?? [])
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->all();

        return [$reportDate, $pelangganIds];
    }

    private function resolveDateRange(Request $request): array
    {
        $startDate = $request->date('startDate')?->format('Y-m-d') ?? now()->startOfMonth()->format('Y-m-d');
        $endDate = $request->date('endDate')?->format('Y-m-d') ?? now()->format('Y-m-d');

        return [$startDate, $endDate];
    }

    private function normalizeMultiSelectFilter(mixed $value): array
    {
        return collect(is_array($value) ? $value : [$value])
            ->filter(fn (mixed $item) => is_scalar($item))
            ->map(fn (mixed $item) => trim((string) $item))
            ->filter()
            ->unique()
            ->values()
            ->all();
    }

    private function normalizeMultiSelectIntegerFilter(mixed $value): array
    {
        return collect(is_array($value) ? $value : [$value])
            ->filter(fn (mixed $item) => is_numeric($item) && (int) $item > 0)
            ->map(fn (mixed $item) => (int) $item)
            ->unique()
            ->values()
            ->all();
    }

    private function applyKunjunganDataTableSearch(Builder $query, Request $request): void
    {
        $searchValue = trim((string) $request->input('search.value', ''));

        if ($searchValue === '') {
            return;
        }

        $likeSearch = '%'.$searchValue.'%';
        $normalizedDate = $this->normalizeDateSearchKeyword($searchValue);

        $query->where(function (Builder $searchQuery) use ($likeSearch, $normalizedDate) {
            $searchQuery
                ->where('nomer_billing', 'like', $likeSearch)
                ->when($normalizedDate !== null, fn (Builder $q) => $q->orWhereDate('tanggal_reg', $normalizedDate))
                ->orWhere('nama_pasien', 'like', $likeSearch)
                ->orWhere('status_layanan', 'like', $likeSearch)
                ->orWhere('dokter', 'like', $likeSearch)
                ->orWhere('poli', 'like', $likeSearch)
                ->orWhere('penjamin', 'like', $likeSearch)
                ->orWhereRaw('CAST(total_tagihan AS CHAR) like ?', [$likeSearch]);
        });
    }

    private function applyPenjualanObatDataTableSearch(Builder $query, Request $request): void
    {
        $searchValue = trim((string) $request->input('search.value', ''));

        if ($searchValue === '') {
            return;
        }

        $likeSearch = '%'.$searchValue.'%';
        $normalizedDate = $this->normalizeDateSearchKeyword($searchValue);

        $query->where(function (Builder $searchQuery) use ($likeSearch, $normalizedDate) {
            $searchQuery
                ->where('nomer_transaksi', 'like', $likeSearch)
                ->when($normalizedDate !== null, fn (Builder $q) => $q->orWhereDate('tanggal', $normalizedDate))
                ->orWhere('nama_pelanggan', 'like', $likeSearch)
                ->orWhere('jenis_jual', 'like', $likeSearch)
                ->orWhere('kode_gudang', 'like', $likeSearch)
                ->orWhere('nama_rekening', 'like', $likeSearch)
                ->orWhere('keterangan', 'like', $likeSearch)
                ->orWhereRaw('CAST(ongkir AS CHAR) like ?', [$likeSearch])
                ->orWhereRaw('CAST(ppn AS CHAR) like ?', [$likeSearch])
                ->orWhereRaw('CAST(grandtotal AS CHAR) like ?', [$likeSearch]);
        });
    }
}
