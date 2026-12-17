<?php

namespace App\Services;

use DateTimeInterface;
use PhpOffice\PhpSpreadsheet\Cell\Cell;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Chart\Chart;
use PhpOffice\PhpSpreadsheet\Chart\DataSeries;
use PhpOffice\PhpSpreadsheet\Chart\DataSeriesValues;
use PhpOffice\PhpSpreadsheet\Chart\Legend;
use PhpOffice\PhpSpreadsheet\Chart\PlotArea;
use PhpOffice\PhpSpreadsheet\Chart\Title;
use PhpOffice\PhpSpreadsheet\Shared\Date;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Conditional;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\PageSetup;
use PhpOffice\PhpSpreadsheet\Worksheet\Table;
use PhpOffice\PhpSpreadsheet\Worksheet\Table\TableStyle;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use RuntimeException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class XlsxReportExporter
{
    public function download(string $filename, array $sheets): BinaryFileResponse
    {
        abort_if($sheets === [], 422, 'At least one worksheet is required.');

        $workbook = new Spreadsheet;
        $workbook->removeSheetByIndex(0);

        foreach (array_values($sheets) as $index => $definition) {
            $rows = $definition['rows'] ?? [];
            if (! is_array($rows) || count($rows) > 1_048_575) {
                throw new RuntimeException('A worksheet contains an invalid or oversized row set.');
            }

            $sheet = $workbook->createSheet($index);
            $sheet->setTitle($this->sheetName((string) ($definition['name'] ?? 'Sheet '.($index + 1))));
            $headerRow = max(1, (int) ($definition['header_row'] ?? 1));
            $headers = array_map(
                fn ($header) => mb_strtolower((string) $header),
                $rows[$headerRow - 1] ?? []
            );
            $unitColumn = array_search('measurement unit', $headers, true);
            $maxColumns = 0;

            foreach (array_values($rows) as $rowIndex => $row) {
                if (! is_array($row) || count($row) > 16_384) {
                    throw new RuntimeException('A worksheet contains an invalid or oversized row.');
                }

                $excelRow = $rowIndex + 1;
                $maxColumns = max($maxColumns, count($row));
                foreach (array_values($row) as $columnIndex => $value) {
                    $cell = $sheet->getCell([$columnIndex + 1, $excelRow]);
                    $formatHeader = (string) ($rows[$headerRow - 1][$columnIndex] ?? '');
                    if ($headerRow > 1 && $excelRow > $headerRow && $columnIndex === 1) {
                        $formatHeader = (string) ($row[0] ?? $formatHeader);
                    }
                    if (
                        $unitColumn !== false
                        && preg_match('/target|achieved/i', $formatHeader)
                        && preg_match('/usd|lrd|dollar|currency|money|amount|\\$/i', (string) ($row[$unitColumn] ?? ''))
                    ) {
                        $formatHeader = 'Amount';
                    }
                    $this->setCellValue($cell, $value, $formatHeader);
                }
            }

            if ($maxColumns === 0 || count($rows) < $headerRow) {
                continue;
            }

            $lastColumn = $sheet->getHighestColumn();
            $lastRow = $sheet->getHighestRow();
            $headerRange = 'A'.$headerRow.':'.$lastColumn.$headerRow;
            $sheet->getStyle($headerRange)->applyFromArray([
                'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
                'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '0F2A5C']],
                'alignment' => ['vertical' => 'center', 'wrapText' => true],
            ]);
            if ($headerRow > 1) {
                $sheet->getStyle('A1:'.$lastColumn.'1')->applyFromArray([
                    'font' => ['bold' => true, 'size' => 12, 'color' => ['rgb' => '0F2A5C']],
                    'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'EAF0F8']],
                ]);
            }
            $sheet->getRowDimension($headerRow)->setRowHeight(30);
            $sheet->freezePane('A'.($headerRow + 1));
            if ($lastRow > $headerRow) {
                $sheet->setAutoFilter('A'.$headerRow.':'.$lastColumn.$lastRow);
                $this->applyStatusFormatting($sheet, $rows[$headerRow - 1], $headerRow + 1, $lastRow);
                if ($headerRow === 1) {
                    $table = new Table('A1:'.$lastColumn.$lastRow, 'ReportTable'.($index + 1));
                    $tableStyle = new TableStyle;
                    $tableStyle->setTheme(TableStyle::TABLE_STYLE_MEDIUM2);
                    $tableStyle->setShowRowStripes(true);
                    $table->setStyle($tableStyle);
                    $sheet->addTable($table);
                }
            }

            for ($column = 1; $column <= $maxColumns; $column++) {
                $letter = $sheet->getCell([$column, 1])->getColumn();
                $sheet->getStyle($letter.'1:'.$letter.$lastRow)
                    ->getAlignment()
                    ->setVertical('top')
                    ->setWrapText(true);
                $maxLength = 12;
                for ($row = 1; $row <= $lastRow; $row++) {
                    $maxLength = max($maxLength, mb_strlen((string) $sheet->getCell($letter.$row)->getValue()));
                }
                $sheet->getColumnDimension($letter)->setWidth(min(44, $maxLength + 2));
            }

            $sheet->getPageSetup()
                ->setOrientation(PageSetup::ORIENTATION_LANDSCAPE)
                ->setFitToWidth(1)
                ->setFitToHeight(0);
            $sheet->getPageSetup()->setFitToPage(true);
            $sheet->getPageMargins()->setTop(0.5)->setBottom(0.5)->setLeft(0.3)->setRight(0.3);
            $sheet->getHeaderFooter()->setOddFooter('&LInternal — Authorized Personnel&CPage &P of &N');
            $sheet->setShowGridlines(false);
            if (isset($definition['chart']) && $lastRow > $headerRow) {
                $this->addChart($sheet, $definition['chart'], $headerRow, $lastRow, $index);
            }
        }

        $workbook->setActiveSheetIndex(0);
        $path = tempnam(sys_get_temp_dir(), 'retd-xlsx-');
        if ($path === false) {
            throw new RuntimeException('Unable to allocate a temporary workbook file.');
        }

        try {
            $writer = new Xlsx($workbook);
            $writer->setIncludeCharts(true);
            $writer->save($path);
        } catch (\Throwable $exception) {
            if (is_file($path)) {
                unlink($path);
            }
            throw $exception;
        } finally {
            $workbook->disconnectWorksheets();
        }

        return response()->download($path, $filename, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ])->deleteFileAfterSend(true);
    }

    private function setCellValue(Cell $cell, mixed $value, string $header): void
    {
        if ($value === null || $value === '') {
            $cell->setValueExplicit(null, DataType::TYPE_NULL);

            return;
        }

        if ($value instanceof DateTimeInterface) {
            $cell->setValue(Date::PHPToExcel($value));
            $cell->getStyle()->getNumberFormat()->setFormatCode('yyyy-mm-dd');

            return;
        }

        if (
            is_string($value)
            && preg_match('/^\d{4}-\d{2}-\d{2}(?:[T ][0-9:.+-]+Z?)?$/', $value) === 1
            && preg_match('/date|time|created|verified|due|period start|period end/i', $header) === 1
        ) {
            $date = new \DateTimeImmutable($value);
            if ($date !== false) {
                $cell->setValue(Date::PHPToExcel($date));
                $cell->getStyle()->getNumberFormat()->setFormatCode(str_contains($value, ':') ? 'yyyy-mm-dd hh:mm' : 'yyyy-mm-dd');

                return;
            }
        }

        if (is_int($value) || (is_float($value) && is_finite($value))) {
            $cell->setValue($value);
            $this->applyNumberFormat($cell, $header);

            return;
        }

        $text = is_scalar($value)
            ? (string) $value
            : (json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '');
        $cell->setValueExplicit($text, DataType::TYPE_STRING);
    }

    private function applyNumberFormat(Cell $cell, string $header): void
    {
        $header = mb_strtolower($header);
        $format = match (true) {
            str_contains($header, '%'), str_contains($header, 'rate'), str_contains($header, 'progress') => '0.0"%"',
            str_contains($header, 'amount'), str_contains($header, 'value'),
            str_contains($header, 'due'), str_contains($header, 'balance'),
            str_contains($header, 'tax'), str_contains($header, 'collection'),
            str_contains($header, 'outstanding') => '"$"#,##0.00;[Red]("$"#,##0.00)',
            default => '#,##0.##;[Red]-#,##0.##',
        };
        $cell->getStyle()->getNumberFormat()->setFormatCode($format);
    }

    private function applyStatusFormatting($sheet, array $headers, int $firstRow, int $lastRow): void
    {
        foreach ($headers as $index => $header) {
            if (! preg_match('/status|health|overdue|attribution|outstanding|rate|progress|percent/i', (string) $header)) {
                continue;
            }

            $letter = $sheet->getCell([$index + 1, 1])->getColumn();
            $range = $letter.$firstRow.':'.$letter.$lastRow;
            $rules = [
                ['text' => 'overdue', 'color' => 'FEE2E2', 'font' => '991B1B'],
                ['text' => 'rejected', 'color' => 'FEE2E2', 'font' => '991B1B'],
                ['text' => 'approved', 'color' => 'DCFCE7', 'font' => '166534'],
                ['text' => 'paid', 'color' => 'DCFCE7', 'font' => '166534'],
                ['text' => 'pending', 'color' => 'FEF3C7', 'font' => '92400E'],
            ];
            foreach ($rules as $rule) {
                $conditional = new Conditional;
                $conditional->setConditionType(Conditional::CONDITION_CONTAINSTEXT);
                $conditional->setOperatorType(Conditional::OPERATOR_CONTAINSTEXT);
                $conditional->setText($rule['text']);
                $conditional->getStyle()->getFill()
                    ->setFillType(Fill::FILL_SOLID)
                    ->getStartColor()->setRGB($rule['color']);
                $conditional->getStyle()->getFont()->getColor()->setRGB($rule['font']);
                $sheet->getStyle($range)->setConditionalStyles([
                    ...$sheet->getStyle($range)->getConditionalStyles(),
                    $conditional,
                ]);
            }

            if (preg_match('/outstanding/i', (string) $header)) {
                $this->appendConditionalStyle($sheet, $range, $this->cellIsRule(
                    Conditional::OPERATOR_GREATERTHAN,
                    ['0'],
                    'FEE2E2',
                    '991B1B'
                ));
            }

            if (preg_match('/rate|progress|percent/i', (string) $header)) {
                foreach ([
                    [Conditional::OPERATOR_LESSTHAN, ['60'], 'FEE2E2', '991B1B'],
                    [Conditional::OPERATOR_BETWEEN, ['60', '99.999'], 'FEF3C7', '92400E'],
                    [Conditional::OPERATOR_GREATERTHANOREQUAL, ['100'], 'DCFCE7', '166534'],
                ] as [$operator, $conditions, $fill, $font]) {
                    $this->appendConditionalStyle(
                        $sheet,
                        $range,
                        $this->cellIsRule($operator, $conditions, $fill, $font)
                    );
                }
            }
        }
    }

    private function cellIsRule(string $operator, array $conditions, string $fill, string $font): Conditional
    {
        $conditional = new Conditional;
        $conditional->setConditionType(Conditional::CONDITION_CELLIS);
        $conditional->setOperatorType($operator);
        $conditional->setConditions($conditions);
        $conditional->getStyle()->getFill()
            ->setFillType(Fill::FILL_SOLID)
            ->getStartColor()->setRGB($fill);
        $conditional->getStyle()->getFont()->getColor()->setRGB($font);

        return $conditional;
    }

    private function appendConditionalStyle($sheet, string $range, Conditional $conditional): void
    {
        $sheet->getStyle($range)->setConditionalStyles([
            ...$sheet->getStyle($range)->getConditionalStyles(),
            $conditional,
        ]);
    }

    private function addChart($sheet, array $definition, int $headerRow, int $lastRow, int $index): void
    {
        $categoryColumn = (int) ($definition['category_column'] ?? 0) + 1;
        $dataColumns = array_map(fn ($column) => (int) $column + 1, $definition['data_columns'] ?? []);
        if ($dataColumns === []) {
            return;
        }

        $sheetName = str_replace("'", "''", $sheet->getTitle());
        $categoryLetter = $sheet->getCell([$categoryColumn, $headerRow])->getColumn();
        $categoryRange = sprintf(
            "'%s'!\$%s\$%d:\$%s\$%d",
            $sheetName,
            $categoryLetter,
            $headerRow + 1,
            $categoryLetter,
            $lastRow
        );
        $categories = [
            new DataSeriesValues(DataSeriesValues::DATASERIES_TYPE_STRING, $categoryRange, null, $lastRow - $headerRow),
        ];
        $labels = [];
        $values = [];
        foreach ($dataColumns as $column) {
            $letter = $sheet->getCell([$column, $headerRow])->getColumn();
            $labels[] = new DataSeriesValues(
                DataSeriesValues::DATASERIES_TYPE_STRING,
                sprintf("'%s'!\$%s\$%d", $sheetName, $letter, $headerRow),
                null,
                1
            );
            $values[] = new DataSeriesValues(
                DataSeriesValues::DATASERIES_TYPE_NUMBER,
                sprintf("'%s'!\$%s\$%d:\$%s\$%d", $sheetName, $letter, $headerRow + 1, $letter, $lastRow),
                null,
                $lastRow - $headerRow
            );
        }

        $series = new DataSeries(
            DataSeries::TYPE_BARCHART,
            DataSeries::GROUPING_CLUSTERED,
            range(0, count($dataColumns) - 1),
            $labels,
            array_fill(0, count($dataColumns), $categories[0]),
            $values,
            DataSeries::DIRECTION_COL
        );
        $chart = new Chart(
            'ReportChart'.($index + 1),
            new Title((string) ($definition['title'] ?? 'Report distribution')),
            new Legend(Legend::POSITION_BOTTOM, null, false),
            new PlotArea(null, [$series])
        );
        $chart->setTopLeftPosition((string) ($definition['top_left'] ?? 'J2'));
        $chart->setBottomRightPosition((string) ($definition['bottom_right'] ?? 'T20'));
        $sheet->addChart($chart);
    }

    private function sheetName(string $name): string
    {
        $name = preg_replace('/[\\\\\\/\\?\\*\\[\\]:]/', ' ', $name) ?: 'Report';
        $name = trim(mb_substr($name, 0, 31));

        return $name === '' ? 'Report' : $name;
    }
}
