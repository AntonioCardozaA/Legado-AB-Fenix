<?php

namespace App\Exports\Sheets;

use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\WithColumnWidths;
use Maatwebsite\Excel\Concerns\WithEvents;
use Maatwebsite\Excel\Concerns\WithTitle;
use Maatwebsite\Excel\Events\AfterSheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\PageSetup;

class Lef52124WorkbookSheet implements FromArray, WithColumnWidths, WithEvents, WithTitle
{
    public function __construct(
        private readonly string $sheetTitle,
        private readonly string $reportTitle,
        private readonly string $coverage,
        private readonly array $tableRows,
        private readonly int $headerRow
    ) {
    }

    public function title(): string
    {
        return mb_substr($this->sheetTitle, 0, 31);
    }

    public function array(): array
    {
        return [
            ['ANALISIS LEF 52-12-4'],
            [$this->reportTitle],
            [$this->coverage],
            [],
            ...$this->tableRows,
        ];
    }

    public function columnWidths(): array
    {
        return match (count($this->tableRows[0] ?? [])) {
            4 => ['A' => 25, 'B' => 16, 'C' => 16, 'D' => 16],
            5 => ['A' => 16, 'B' => 10, 'C' => 16, 'D' => 17, 'E' => 22],
            default => ['A' => 16, 'B' => 17, 'C' => 11, 'D' => 25, 'E' => 18, 'F' => 18, 'G' => 18],
        };
    }

    public function registerEvents(): array
    {
        return [
            AfterSheet::class => function (AfterSheet $event): void {
                $sheet = $event->sheet->getDelegate();
                $lastColumn = $sheet->getHighestColumn();
                $lastRow = max(1, $sheet->getHighestRow());
                $tableLastRow = max($this->headerRow, $lastRow);

                foreach ([1, 2, 3] as $row) {
                    $sheet->mergeCells("A{$row}:{$lastColumn}{$row}");
                }

                $sheet->setShowGridlines(false);
                $sheet->getDefaultRowDimension()->setRowHeight(20);
                $sheet->getRowDimension(1)->setRowHeight(25);
                $sheet->getRowDimension(2)->setRowHeight(30);
                $sheet->getRowDimension(3)->setRowHeight(22);
                $sheet->getRowDimension(4)->setRowHeight(8);
                $sheet->getRowDimension($this->headerRow)->setRowHeight(32);

                $sheet->getStyle("A1:{$lastColumn}{$lastRow}")->applyFromArray([
                    'font' => ['name' => 'Arial', 'size' => 10],
                    'alignment' => [
                        'vertical' => Alignment::VERTICAL_CENTER,
                        'wrapText' => true,
                    ],
                ]);

                $sheet->getStyle("A1:{$lastColumn}1")->applyFromArray([
                    'font' => ['bold' => true, 'size' => 11, 'color' => ['rgb' => 'FFFFFF']],
                    'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '1F2348']],
                    'alignment' => [
                        'horizontal' => Alignment::HORIZONTAL_LEFT,
                        'vertical' => Alignment::VERTICAL_CENTER,
                    ],
                ]);
                $sheet->getStyle("A2:{$lastColumn}2")->applyFromArray([
                    'font' => ['bold' => true, 'size' => 15, 'color' => ['rgb' => 'FFFFFF']],
                    'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '2563EB']],
                    'alignment' => [
                        'horizontal' => Alignment::HORIZONTAL_LEFT,
                        'vertical' => Alignment::VERTICAL_CENTER,
                    ],
                ]);
                $sheet->getStyle("A3:{$lastColumn}3")->applyFromArray([
                    'font' => ['italic' => true, 'color' => ['rgb' => '475569']],
                    'alignment' => [
                        'horizontal' => Alignment::HORIZONTAL_LEFT,
                        'vertical' => Alignment::VERTICAL_CENTER,
                    ],
                ]);
                $sheet->getStyle("A{$this->headerRow}:{$lastColumn}{$this->headerRow}")->applyFromArray([
                    'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
                    'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '0F172A']],
                    'alignment' => [
                        'horizontal' => Alignment::HORIZONTAL_CENTER,
                        'vertical' => Alignment::VERTICAL_CENTER,
                    ],
                ]);

                $sheet->getStyle("A{$this->headerRow}:{$lastColumn}{$tableLastRow}")->applyFromArray([
                    'borders' => [
                        'allBorders' => [
                            'borderStyle' => Border::BORDER_THIN,
                            'color' => ['rgb' => 'E2E8F0'],
                        ],
                    ],
                ]);

                for ($row = $this->headerRow + 1; $row <= $tableLastRow; $row++) {
                    if ($row % 2 === 0) {
                        $sheet->getStyle("A{$row}:{$lastColumn}{$row}")->applyFromArray([
                            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'F8FAFC']],
                        ]);
                    }
                }

                $this->applyNumberFormats($sheet, $lastColumn, $tableLastRow);

                $sheet->freezePane('A'.($this->headerRow + 1));
                $sheet->setAutoFilter("A{$this->headerRow}:{$lastColumn}{$this->headerRow}");
                $sheet->getSheetView()->setZoomScale(90);
                $sheet->getPageMargins()->setTop(0.55)->setRight(0.35)->setBottom(0.55)->setLeft(0.35);
                $sheet->getHeaderFooter()->setOddHeader('&LLegado AB Fenix&C52-12-4&R'.$this->sheetTitle);
                $sheet->getHeaderFooter()->setOddFooter('&LReporte consolidado&CDocumento generado automaticamente&RPagina &P de &N');
                $sheet->getPageSetup()
                    ->setOrientation(PageSetup::ORIENTATION_LANDSCAPE)
                    ->setFitToWidth(1)
                    ->setFitToHeight(0);
                $sheet->getTabColor()->setRGB($this->tabColor());
            },
        ];
    }

    private function applyNumberFormats($sheet, string $lastColumn, int $lastRow): void
    {
        if ($lastRow < $this->headerRow + 1) {
            return;
        }

        foreach (range('A', $lastColumn) as $column) {
            $heading = mb_strtoupper((string) $sheet->getCell($column.$this->headerRow)->getValue());

            if (str_contains($heading, 'LEF') || str_contains($heading, 'SEM')) {
                $sheet->getStyle("{$column}".($this->headerRow + 1).":{$column}{$lastRow}")
                    ->getNumberFormat()
                    ->setFormatCode('0.00;[Red]-0.00;-');
            } elseif (str_contains($heading, 'ANIO') || str_contains($heading, 'POSICION')) {
                $sheet->getStyle("{$column}".($this->headerRow + 1).":{$column}{$lastRow}")
                    ->getNumberFormat()
                    ->setFormatCode('0');
            }

        }
    }

    private function tabColor(): string
    {
        return match (true) {
            str_contains(mb_strtolower($this->sheetTitle), '52') => '16A34A',
            str_contains(mb_strtolower($this->sheetTitle), '12') => '2563EB',
            str_contains(mb_strtolower($this->sheetTitle), '4') => 'D97706',
            default => '1F2348',
        };
    }
}
