<?php

namespace App\Http\Controllers\Pembelian;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Concerns\AppliesDataTableSorting;
use App\Http\Controllers\Concerns\FormatsDataTableDates;
use App\Http\Controllers\Concerns\StreamsCsvExport;
use App\Http\Requests\Pembelian\ImportInvoicePembelianRequest;
use App\Http\Requests\Pembelian\StoreInvoicePembelianRequest;
use App\Http\Requests\Pembelian\UpdateInvoicePembelianRequest;
use App\Models\FakturPembelian;
use App\Services\Pembelian\InvoicePembelianImportException;
use App\Services\Pembelian\InvoicePembelianImportService;
use App\Services\Pembelian\InvoicePembelianService;
use App\Services\PreferensiPerusahaanService;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;
use RuntimeException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;
use Yajra\DataTables\Facades\DataTables;

class InvoicePembelianController extends Controller
{
    use AppliesDataTableSorting;
    use FormatsDataTableDates;
    use StreamsCsvExport;

    public function __construct(
        private readonly InvoicePembelianService $invoicePembelianService,
        private readonly PreferensiPerusahaanService $preferensiPerusahaanService,
        private readonly InvoicePembelianImportService $invoicePembelianImportService,
    ) {
    }

    public function index(Request $request): View
    {
        $startDate = $request->string('startDate')->toString() ?: now()->startOfMonth()->toDateString();
        $endDate = $request->string('endDate')->toString() ?: now()->toDateString();

        return view('pembelian.invoice.index', [
            'page' => 'app',
            'startDate' => $startDate,
            'endDate' => $endDate,
        ]);
    }

    public function loadData(Request $request): JsonResponse
    {
        $startDate = $request->string('startDate')->toString() ?: now()->startOfMonth()->toDateString();
        $endDate = $request->string('endDate')->toString() ?: now()->toDateString();

        $query = $this->invoicePembelianService->getIndexQuery($startDate, $endDate);

        return DataTables::eloquent($query)
            ->editColumn('tanggal_faktur', fn (FakturPembelian $fakturPembelian) => $this->formatDataTableDate($fakturPembelian->tanggal_faktur))
            ->editColumn('tanggal_jatuh_tempo', fn (FakturPembelian $fakturPembelian) => $this->formatDataTableDate($fakturPembelian->tanggal_jatuh_tempo))
            ->filterColumn('tanggal_faktur', fn (Builder $query, string $keyword) => $this->applyDataTableDateFilter($query, 'faktur_pembelian.tanggal_faktur', $keyword))
            ->filterColumn('tanggal_jatuh_tempo', fn (Builder $query, string $keyword) => $this->applyDataTableDateFilter($query, 'faktur_pembelian.tanggal_jatuh_tempo', $keyword))
            ->order(fn (Builder $query) => $this->applyDataTableOrder($query, $request))
            ->addColumn('nomer_link', fn (FakturPembelian $fakturPembelian) => route('pembelian.invoice.read', $fakturPembelian))
            ->addColumn('nama_supplier', fn (FakturPembelian $fakturPembelian) => $fakturPembelian->supplier?->nama_supplier)
            ->addColumn('grandtotal_display', fn (FakturPembelian $fakturPembelian) => number_format((float) $fakturPembelian->grandtotal, 0, ',', '.'))
            ->addColumn('sudah_terbayar_display', fn (FakturPembelian $fakturPembelian) => number_format((float) $fakturPembelian->sudah_terbayar, 0, ',', '.'))
            ->addColumn('status_text', function (FakturPembelian $fakturPembelian) {
                return (int) $fakturPembelian->sudah_terbayar >= (int) $fakturPembelian->grandtotal
                    ? 'Sudah Lunas'
                    : 'Belum Lunas';
            })
            ->toJson();
    }

    public function exportCsv(Request $request): StreamedResponse
    {
        $data = $request->validate([
            'startDate' => ['required', 'date_format:Y-m-d'],
            'endDate' => ['required', 'date_format:Y-m-d', 'after_or_equal:startDate'],
        ]);

        return $this->streamCsvExport(
            $request,
            $this->invoicePembelianService->getIndexQuery($data['startDate'], $data['endDate']),
            'invoice-pembelian',
            ['Nomor faktur', 'Tanggal faktur', 'Tgl jatuh tempo', 'Supplier', 'Kode bangsal', 'Kategori faktur', 'Grandtotal', 'Sudah terbayar', 'Status'],
            fn (FakturPembelian $item) => [
                (string) $item->nomer_faktur,
                optional($item->tanggal_faktur)->format('Y-m-d'),
                optional($item->tanggal_jatuh_tempo)->format('Y-m-d'),
                (string) ($item->supplier?->nama_supplier ?? ''),
                (string) $item->kode_bangsal,
                (string) $item->kategori_faktur,
                $this->csvNumber($item->grandtotal),
                $this->csvNumber($item->sudah_terbayar),
                (float) $item->sudah_terbayar >= (float) $item->grandtotal ? 'Sudah Lunas' : 'Belum Lunas',
            ]
        );
    }

    public function read(FakturPembelian $fakturPembelian): View
    {
        $fakturPembelian->load(['supplier', 'akunHutang', 'rincian.coa']);

        return view('pembelian.invoice.read', [
            'page' => 'app',
            'invoicePembelian' => $fakturPembelian,
            'canMutate' => (float) $fakturPembelian->sudah_terbayar <= 0
                && ! $fakturPembelian->pembayaranPembelianRincis()->exists(),
        ]);
    }

    public function importForm(): View
    {
        return view('pembelian.invoice.import', [
            'page' => 'app',
            'phpUploadMaxFileSize' => ini_get('upload_max_filesize') ?: 'tidak diketahui',
            'phpPostMaxSize' => ini_get('post_max_size') ?: 'tidak diketahui',
        ]);
    }

    public function importTemplate(): BinaryFileResponse
    {
        $template = $this->invoicePembelianImportService->buildTemplate();

        return response()
            ->download(
                $template['output_path'],
                $template['download_name'],
                ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'],
            )
            ->deleteFileAfterSend(true);
    }

    public function import(ImportInvoicePembelianRequest $request): RedirectResponse
    {
        try {
            $result = DB::transaction(
                fn () => $this->invoicePembelianImportService->importFromXlsx($request->file('file'), $this->actor())
            );
        } catch (InvoicePembelianImportException $exception) {
            return back()->withErrors(['file' => $exception->errors()]);
        } catch (Throwable $throwable) {
            report($throwable);

            return back()->withErrors(['file' => 'File gagal diproses. Pastikan file sesuai template.']);
        }

        return redirect()
            ->route('pembelian.invoice.index')
            ->with('success', sprintf('Import berhasil. %d invoice pembelian dibuat (%s).', $result['created'], implode(', ', $result['nomer'])));
    }

    public function create(): View
    {
        return view('pembelian.invoice.create', [
            'page' => 'app',
            ...$this->formOptions(),
        ]);
    }

    public function store(StoreInvoicePembelianRequest $request): RedirectResponse
    {
        $invoice = $this->invoicePembelianService->create($request->validated(), $this->actor());

        return redirect()->route('pembelian.invoice.read', $invoice)
            ->with('success', 'Invoice pembelian berhasil dibuat.');
    }

    public function edit(FakturPembelian $fakturPembelian): View|RedirectResponse
    {
        try {
            $this->invoicePembelianService->ensureMutable($fakturPembelian);
        } catch (RuntimeException $exception) {
            return redirect()->route('pembelian.invoice.read', $fakturPembelian)->with('error', $exception->getMessage());
        }

        $fakturPembelian->load(['supplier', 'akunHutang', 'rincian.coa']);

        return view('pembelian.invoice.edit', [
            'page' => 'app',
            'invoicePembelian' => $fakturPembelian,
            ...$this->formOptions($fakturPembelian),
        ]);
    }

    public function update(UpdateInvoicePembelianRequest $request, FakturPembelian $fakturPembelian): RedirectResponse
    {
        try {
            $invoice = $this->invoicePembelianService->update($fakturPembelian, $request->validated(), $this->actor());
        } catch (RuntimeException $exception) {
            return back()->withInput()->with('error', $exception->getMessage());
        }

        return redirect()->route('pembelian.invoice.read', $invoice)
            ->with('success', 'Invoice pembelian berhasil diperbarui.');
    }

    public function destroy(FakturPembelian $fakturPembelian): RedirectResponse
    {
        try {
            $this->invoicePembelianService->delete($fakturPembelian, $this->actor());
        } catch (RuntimeException $exception) {
            return redirect()->route('pembelian.invoice.read', $fakturPembelian)->with('error', $exception->getMessage());
        }

        return redirect()->route('pembelian.invoice.index')->with('success', 'Invoice pembelian berhasil dihapus.');
    }

    public function print(FakturPembelian $fakturPembelian): View
    {
        $printIdentity = $this->preferensiPerusahaanService->getPrintIdentity();

        return view('pembelian.invoice.print', [
            'page' => 'app',
            'invoicePembelian' => $fakturPembelian->load(['supplier', 'rincian.coa']),
            'namaRumahSakit' => $printIdentity['namaRumahSakit'],
            'printedAt' => Carbon::now(),
            'namaPetugas' => auth()->user()?->name ?? '(Nama Petugas)',
        ]);
    }

    private function formOptions(?FakturPembelian $invoice = null): array
    {
        return [
            'supplierOptions' => $this->invoicePembelianService->getSupplierOptions($invoice),
            'payableCoaOptions' => $this->invoicePembelianService->getPayableCoaOptions(),
            'purchasingCoaOptions' => $this->invoicePembelianService->getPurchasingCoaOptions(),
        ];
    }

    private function applyDataTableOrder(Builder $query, Request $request): void
    {
        $sortSupplier = function (Builder $q, string $dir): void {
            $this->joinSortRelation($q, 'faktur_pembelian', 'supplier as sort_supplier', 'faktur_pembelian.supplier_id', 'sort_supplier.id');
            $q->orderBy('sort_supplier.nama_supplier', $dir)->orderBy('faktur_pembelian.id', $dir);
        };

        $this->applyDataTableSorting(
            $query,
            $request,
            [
                'nomer_faktur' => fn (Builder $q, string $dir) => $q->orderBy('faktur_pembelian.nomer_faktur', $dir),
                'tanggal_faktur' => fn (Builder $q, string $dir) => $q->orderBy('faktur_pembelian.tanggal_faktur', $dir)->orderBy('faktur_pembelian.id', $dir),
                'tanggal_jatuh_tempo' => fn (Builder $q, string $dir) => $q->orderBy('faktur_pembelian.tanggal_jatuh_tempo', $dir)->orderBy('faktur_pembelian.id', $dir),
                'supplier.nama_supplier' => $sortSupplier,
                'nama_supplier' => $sortSupplier,
                'grandtotal' => fn (Builder $q, string $dir) => $q->orderBy('faktur_pembelian.grandtotal', $dir),
                'grandtotal_display' => fn (Builder $q, string $dir) => $q->orderBy('faktur_pembelian.grandtotal', $dir),
                'sudah_terbayar' => fn (Builder $q, string $dir) => $q->orderBy('faktur_pembelian.sudah_terbayar', $dir),
                'sudah_terbayar_display' => fn (Builder $q, string $dir) => $q->orderBy('faktur_pembelian.sudah_terbayar', $dir),
                'status_proses' => fn (Builder $q, string $dir) => $q->orderByRaw("CASE WHEN COALESCE(faktur_pembelian.sudah_terbayar, 0) >= COALESCE(faktur_pembelian.grandtotal, 0) THEN 1 ELSE 0 END {$dir}"),
                'status_text' => fn (Builder $q, string $dir) => $q->orderByRaw("CASE WHEN COALESCE(faktur_pembelian.sudah_terbayar, 0) >= COALESCE(faktur_pembelian.grandtotal, 0) THEN 1 ELSE 0 END {$dir}"),
            ],
            fn (Builder $q) => $q->orderByDesc('faktur_pembelian.tanggal_faktur')->orderByDesc('faktur_pembelian.id'),
        );
    }

    private function actor(): string
    {
        return auth()->user()?->name ?? auth()->user()?->email ?? 'system';
    }
}
