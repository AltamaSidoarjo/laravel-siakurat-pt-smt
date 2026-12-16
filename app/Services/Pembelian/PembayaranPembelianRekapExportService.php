<?php

namespace App\Services\Pembelian;

use App\Models\PembayaranPembelian;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

class PembayaranPembelianRekapExportService
{
    private const NUMBER_FORMAT = '#,##0.00_);(#,##0.00);0.00_)';

    public function __construct(
        private readonly PembayaranPembelianService $pembayaranPembelianService,
    ) {}

    /**
     * Buat file Excel (.xlsx) Rekap Pembayaran Pembelian beserta rinciannya dalam 1 sheet
     * menggunakan fitur Excel Row Grouping (default expanded semua).
     *
     * Export ini hanya mengikuti filter tanggal, supplier, dan akun bank (mengabaikan pencarian teks).
     *
     * @param  list<int>  $supplierIds
     * @param  list<int>  $akunBankIds
     * @return array{output_path: string, download_name: string}
     */
    public function exportExcel(
        string $startDate,
        string $endDate,
        array $supplierIds = [],
        array $akunBankIds = [],
    ): array {
        $pembayarans = $this->pembayaranPembelianService->getIndexQuery(
            startDate: $startDate,
            endDate: $endDate,
            supplierIds: $supplierIds,
            akunBankIds: $akunBankIds,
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

        $spreadsheet = new Spreadsheet;
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Rekap Pembayaran');
        $sheet->setShowSummaryBelow(false);

        $this->writeHeaderRow($sheet);

        $currentRow = 2;

        foreach ($pembayarans as $pembayaran) {
            $this->writePembayaranRow($sheet, $currentRow, $pembayaran);
            $currentRow++;

            $currentRow = $this->writeRincianBlock($sheet, $currentRow, $pembayaran);
        }

        $lastRow = max(1, $currentRow - 1);
        $this->applyColumnWidthsAndSheetSettings($sheet, $lastRow);

        $outputDirectory = storage_path('app/temp/rekap-pembayaran-pembelian');
        File::ensureDirectoryExists($outputDirectory);

        $outputPath = $outputDirectory.DIRECTORY_SEPARATOR.Str::uuid()->toString().'.xlsx';
        $downloadName = sprintf(
            'rekap-pembayaran-pembelian-%s-%s.xlsx',
            str_replace('-', '', $startDate),
            str_replace('-', '', $endDate),
        );

        $writer = new Xlsx($spreadsheet);
        $writer->save($outputPath);
        $spreadsheet->disconnectWorksheets();
        unset($spreadsheet);

        return [
            'output_path' => $outputPath,
            'download_name' => $downloadName,
        ];
    }

    private function writeHeaderRow(Worksheet $sheet): void
    {
        $headers = [
            'A' => 'Nomor',
            'B' => 'Tanggal',
            'C' => 'Supplier',
            'D' => 'Akun Bank',
            'E' => 'Jumlah Pembayaran',
            'F' => 'Keterangan',
        ];

        foreach ($headers as $col => $label) {
            $sheet->setCellValueExplicit($col.'1', $label, DataType::TYPE_STRING);
        }

        $sheet->getStyle('A1:F1')->applyFromArray([
            'font' => [
                'bold' => true,
                'color' => ['rgb' => '334155'],
            ],
            'fill' => [
                'fillType' => Fill::FILL_SOLID,
                'startColor' => ['rgb' => 'F8FAFC'],
            ],
            'borders' => [
                'bottom' => [
                    'borderStyle' => Border::BORDER_MEDIUM,
                    'color' => ['rgb' => 'CBD5E1'],
                ],
            ],
            'alignment' => [
                'vertical' => Alignment::VERTICAL_CENTER,
            ],
        ]);
        $sheet->getStyle('E1')->getAlignment()->setHorizontal(Alignment::HORIZONTAL_RIGHT);
        $sheet->getRowDimension(1)->setRowHeight(22);
    }

    private function writePembayaranRow(Worksheet $sheet, int $row, PembayaranPembelian $pembayaran): void
    {
        $supplier = trim(($pembayaran->supplier?->kode_supplier ?? '').' - '.($pembayaran->supplier?->nama_supplier ?? ''), ' -');
        $akunBank = trim(($pembayaran->akunBank?->kode ?? '').' - '.($pembayaran->akunBank?->nama ?? ''), ' -');

        $sheet->setCellValueExplicit("A{$row}", (string) $pembayaran->nomer_pembayaran, DataType::TYPE_STRING);
        $sheet->setCellValueExplicit("B{$row}", optional($pembayaran->tanggal)->format('Y-m-d') ?? '', DataType::TYPE_STRING);
        $sheet->setCellValueExplicit("C{$row}", $supplier, DataType::TYPE_STRING);
        $sheet->setCellValueExplicit("D{$row}", $akunBank, DataType::TYPE_STRING);
        $sheet->setCellValueExplicit("E{$row}", $pembayaran->nominalBankKeluar(), DataType::TYPE_NUMERIC);
        $sheet->setCellValueExplicit("F{$row}", (string) ($pembayaran->keterangan ?? ''), DataType::TYPE_STRING);

        $sheet->getStyle("A{$row}:F{$row}")->applyFromArray([
            'font' => [
                'bold' => true,
                'color' => ['rgb' => '0F172A'],
            ],
            'fill' => [
                'fillType' => Fill::FILL_SOLID,
                'startColor' => ['rgb' => 'F0FDF4'],
            ],
            'alignment' => [
                'vertical' => Alignment::VERTICAL_CENTER,
            ],
        ]);
        $sheet->getStyle("E{$row}")->getNumberFormat()->setFormatCode(self::NUMBER_FORMAT);
        $sheet->getStyle("E{$row}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_RIGHT);
    }

    private function writeRincianBlock(Worksheet $sheet, int $startRow, PembayaranPembelian $pembayaran): int
    {
        $currentRow = $startRow;

        $subHeaders = [
            'A' => 'No. Faktur',
            'B' => 'Tanggal',
            'C' => '',
            'D' => '',
            'E' => 'Rincian Pembayaran',
            'F' => '',
        ];

        foreach ($subHeaders as $col => $label) {
            $sheet->setCellValueExplicit("{$col}{$currentRow}", $label, DataType::TYPE_STRING);
        }

        $sheet->getStyle("A{$currentRow}:F{$currentRow}")->applyFromArray([
            'font' => [
                'bold' => true,
                'color' => ['rgb' => '475569'],
            ],
            'fill' => [
                'fillType' => Fill::FILL_SOLID,
                'startColor' => ['rgb' => 'F1F5F9'],
            ],
            'alignment' => [
                'vertical' => Alignment::VERTICAL_CENTER,
            ],
        ]);
        $sheet->getStyle("E{$currentRow}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_RIGHT);
        $this->markAsExpandedChildRow($sheet, $currentRow);
        $currentRow++;

        $firstAmountRow = $currentRow;
        $hasAmountRows = false;
        $detailIndex = 0;

        foreach ($pembayaran->rincian as $rincian) {
            $faktur = $rincian->fakturPembelian;
            $detailBg = $detailIndex % 2 === 1 ? 'FAFBFD' : 'FFFFFF';

            $sheet->setCellValueExplicit("A{$currentRow}", (string) ($faktur?->nomer_faktur ?? '-'), DataType::TYPE_STRING);
            $sheet->setCellValueExplicit("B{$currentRow}", optional($faktur?->tanggal_faktur)->format('Y-m-d') ?? '', DataType::TYPE_STRING);
            $sheet->setCellValueExplicit("C{$currentRow}", '', DataType::TYPE_STRING);
            $sheet->setCellValueExplicit("D{$currentRow}", '', DataType::TYPE_STRING);
            $sheet->setCellValueExplicit("E{$currentRow}", (float) $rincian->nominal_bayar, DataType::TYPE_NUMERIC);
            $sheet->setCellValueExplicit("F{$currentRow}", '', DataType::TYPE_STRING);

            $sheet->getStyle("A{$currentRow}:F{$currentRow}")->applyFromArray([
                'font' => [
                    'color' => ['rgb' => '334155'],
                ],
                'fill' => [
                    'fillType' => Fill::FILL_SOLID,
                    'startColor' => ['rgb' => $detailBg],
                ],
                'alignment' => [
                    'vertical' => Alignment::VERTICAL_CENTER,
                ],
            ]);
            $sheet->getStyle("E{$currentRow}")->getNumberFormat()->setFormatCode(self::NUMBER_FORMAT);
            $sheet->getStyle("E{$currentRow}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_RIGHT);
            $this->markAsExpandedChildRow($sheet, $currentRow);

            $hasAmountRows = true;
            $detailIndex++;
            $currentRow++;
        }

        $potonganAdminRaw = (float) ($pembayaran->potongan_admin ?? 0);
        if (abs($potonganAdminRaw) >= 0.005) {
            $akunPotongan = $pembayaran->akunPotonganAdmin
                ? trim(($pembayaran->akunPotonganAdmin->kode ?? '').' - '.($pembayaran->akunPotonganAdmin->nama ?? ''), ' -')
                : '';
            $potonganLabel = $akunPotongan !== ''
                ? "Potongan Admin ({$akunPotongan})"
                : 'Potongan Admin';

            $sheet->setCellValueExplicit("A{$currentRow}", '', DataType::TYPE_STRING);
            $sheet->setCellValueExplicit("B{$currentRow}", '', DataType::TYPE_STRING);
            $sheet->setCellValueExplicit("C{$currentRow}", '', DataType::TYPE_STRING);
            $sheet->setCellValueExplicit("D{$currentRow}", $potonganLabel, DataType::TYPE_STRING);
            $sheet->setCellValueExplicit("E{$currentRow}", -$potonganAdminRaw, DataType::TYPE_NUMERIC);
            $sheet->setCellValueExplicit("F{$currentRow}", '', DataType::TYPE_STRING);

            $sheet->getStyle("A{$currentRow}:F{$currentRow}")->applyFromArray([
                'font' => [
                    'italic' => true,
                    'color' => ['rgb' => '92400E'],
                ],
                'fill' => [
                    'fillType' => Fill::FILL_SOLID,
                    'startColor' => ['rgb' => 'FFFBEB'],
                ],
                'alignment' => [
                    'vertical' => Alignment::VERTICAL_CENTER,
                ],
            ]);
            $sheet->getStyle("E{$currentRow}")->getNumberFormat()->setFormatCode(self::NUMBER_FORMAT);
            $sheet->getStyle("E{$currentRow}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_RIGHT);
            $this->markAsExpandedChildRow($sheet, $currentRow);

            $hasAmountRows = true;
            $currentRow++;
        }

        $lastAmountRow = $currentRow - 1;

        $sheet->setCellValueExplicit("A{$currentRow}", '', DataType::TYPE_STRING);
        $sheet->setCellValueExplicit("B{$currentRow}", '', DataType::TYPE_STRING);
        $sheet->setCellValueExplicit("C{$currentRow}", '', DataType::TYPE_STRING);
        $sheet->setCellValueExplicit("D{$currentRow}", 'Total', DataType::TYPE_STRING);

        if ($hasAmountRows) {
            $sheet->setCellValue("E{$currentRow}", "=SUM(E{$firstAmountRow}:E{$lastAmountRow})");
        } else {
            $sheet->setCellValueExplicit("E{$currentRow}", 0.0, DataType::TYPE_NUMERIC);
        }

        $sheet->setCellValueExplicit("F{$currentRow}", '', DataType::TYPE_STRING);

        $sheet->getStyle("A{$currentRow}:F{$currentRow}")->applyFromArray([
            'font' => [
                'bold' => true,
                'color' => ['rgb' => '065F46'],
            ],
            'fill' => [
                'fillType' => Fill::FILL_SOLID,
                'startColor' => ['rgb' => 'ECFDF5'],
            ],
            'borders' => [
                'top' => [
                    'borderStyle' => Border::BORDER_THIN,
                    'color' => ['rgb' => 'A7F3D0'],
                ],
            ],
            'alignment' => [
                'vertical' => Alignment::VERTICAL_CENTER,
            ],
        ]);
        $sheet->getStyle("D{$currentRow}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_RIGHT);
        $sheet->getStyle("E{$currentRow}")->getNumberFormat()->setFormatCode(self::NUMBER_FORMAT);
        $sheet->getStyle("E{$currentRow}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_RIGHT);
        $this->markAsExpandedChildRow($sheet, $currentRow);

        return $currentRow + 1;
    }

    private function markAsExpandedChildRow(Worksheet $sheet, int $row): void
    {
        $sheet->getRowDimension($row)
            ->setOutlineLevel(1)
            ->setVisible(true);
    }

    private function applyColumnWidthsAndSheetSettings(Worksheet $sheet, int $lastRow): void
    {
        $sheet->getStyle("A1:F{$lastRow}")->applyFromArray([
            'borders' => [
                'allBorders' => [
                    'borderStyle' => Border::BORDER_THIN,
                    'color' => ['rgb' => 'E2E8F0'],
                ],
            ],
        ]);

        $sheet->getColumnDimension('A')->setWidth(22);
        $sheet->getColumnDimension('B')->setWidth(14);
        $sheet->getColumnDimension('C')->setWidth(30);
        $sheet->getColumnDimension('D')->setWidth(36);
        $sheet->getColumnDimension('E')->setWidth(22);
        $sheet->getColumnDimension('F')->setWidth(46);

        $sheet->freezePane('A2');
    }
}
