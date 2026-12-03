<?php

namespace App\Services\Reports;

use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Chart\Chart;
use PhpOffice\PhpSpreadsheet\Chart\DataSeries;
use PhpOffice\PhpSpreadsheet\Chart\DataSeriesValues;
use PhpOffice\PhpSpreadsheet\Chart\Legend;
use PhpOffice\PhpSpreadsheet\Chart\PlotArea;
use PhpOffice\PhpSpreadsheet\Chart\Title;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\Drawing;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

/**
 * The dashboard report as a workbook: a Summary sheet (letterhead, signature seal or "unsigned draft",
 * key figures and native charts of billed vs collected and the portfolio) and one sheet per table with
 * a frozen header and filter dropdowns. Tables come from DashboardReportData::tables().
 */
class DashboardExcel
{
    /**
     * @param  array<string, mixed>  $d  the 'dashboard' part of DashboardReportData::build()
     * @param  array<string, mixed>  $letterhead
     * @param  array<string, string>|null  $signature
     */
    public function render(string $title, array $d, array $letterhead, ?array $signature, string $sealPng): string
    {
        $tables = DashboardReportData::tables($d);
        $book = new Spreadsheet();
        $book->getProperties()->setCreator($letterhead['company_name'])->setTitle($title);
        $summary = $book->getActiveSheet()->setTitle('Summary');

        // One sheet per table (names are unique and at most 31 characters).
        $sheetOf = [];
        $used = ['Summary' => true];
        foreach ($tables as $i => $table) {
            if ($table['name'] === 'Key figures') {
                continue;   // on the Summary sheet
            }
            $name = $this->sheetName($table['name'], $used);
            $sheetOf[$i] = $name;
            $sheet = $book->createSheet()->setTitle($name);
            $sheet->fromArray($table['columns'], null, 'A1');
            $matrix = array_map(fn ($r) => array_map(fn ($v) => is_scalar($v) || $v === null ? $v : json_encode($v), $r), $table['rows']);
            if ($matrix) {
                $sheet->fromArray($matrix, null, 'A2', true);
            }
            $cols = max(1, count($table['columns']));
            $last = Coordinate::stringFromColumnIndex($cols);
            $lastRow = max(2, count($table['rows']) + 1);
            $head = $sheet->getStyle("A1:{$last}1");
            $head->getFont()->setBold(true)->getColor()->setRGB('FFFFFF');
            $head->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('1E3A5F');
            foreach ($table['money'] as $col) {
                $letter = Coordinate::stringFromColumnIndex($col + 1);
                $sheet->getStyle("{$letter}2:{$letter}{$lastRow}")->getNumberFormat()->setFormatCode('#,##0.00');
            }
            $sheet->freezePane('A2');
            if (count($table['rows']) > 0) {
                $sheet->setAutoFilter("A1:{$last}{$lastRow}");
            }
            foreach (range(1, $cols) as $c) {
                $sheet->getColumnDimension(Coordinate::stringFromColumnIndex($c))->setAutoSize(true);
            }
        }

        // Summary: letterhead, seal, who and when, key figures.
        if (is_file($letterhead['logo_path'])) {
            (new Drawing())->setPath($letterhead['logo_path'])->setHeight(46)->setCoordinates('B1')->setWorksheet($summary);
        }
        $tmp = tempnam(storage_path('app'), 'seal');
        file_put_contents($tmp, $sealPng);
        (new Drawing())->setPath($tmp)->setHeight(54)->setCoordinates('G1')->setWorksheet($summary);
        register_shutdown_function(fn () => @unlink($tmp));
        $summary->setCellValue('H1', $signature ? 'Digitally signed · '.$signature['name'].' ('.$signature['role'].')' : 'Unsigned draft');
        $summary->setCellValue('H2', $signature ? $signature['at'] : 'Not signed with a signature PIN');
        $summary->setCellValue('H3', $signature ? 'Code '.$signature['code'] : '');
        $summary->getStyle('H1')->getFont()->setBold(true)->setSize(9)->getColor()->setRGB($signature ? 'B45309' : '64748B');
        $summary->getStyle('H2:H3')->getFont()->setSize(8)->getColor()->setRGB('6B7280');
        $summary->getRowDimension(1)->setRowHeight(40);
        $summary->setCellValue('A5', $title)->getStyle('A5')->getFont()->setBold(true)->setSize(16);
        $summary->setCellValue('A6', 'Client: '.($d['client'] ?? '').'   ·   Generated '.now()->format('d M Y H:i'));
        $summary->getStyle('A6')->getFont()->setItalic(true)->getColor()->setRGB('6B7280');
        $r = 8;
        foreach ($d['kpis'] ?? [] as $k) {
            $summary->setCellValue("A{$r}", $k['label'])->setCellValue("B{$r}", $k['value']);
            if (($k['format'] ?? '') === 'inr') {
                $summary->getStyle("B{$r}")->getNumberFormat()->setFormatCode('#,##0.00');
            }
            $r++;
        }
        $summary->getStyle('A8:A'.max(8, $r - 1))->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('F8FAFC');
        $summary->getColumnDimension('A')->setWidth(34);
        $summary->getColumnDimension('B')->setWidth(18);

        // Charts, read from the data sheets: billed vs collected, and the portfolio by status.
        foreach ($tables as $i => $table) {
            if ($table['name'] === 'Billed vs collected' && isset($sheetOf[$i]) && count($table['rows']) > 0) {
                $sh = $sheetOf[$i];
                $n = count($table['rows']) + 1;
                $chart = new Chart('billed', new Title('Billed vs collected'), new Legend(Legend::POSITION_BOTTOM, null, false),
                    new PlotArea(null, [new DataSeries(DataSeries::TYPE_BARCHART, DataSeries::GROUPING_CLUSTERED, [0, 1],
                        [new DataSeriesValues('String', "'{$sh}'!\$B\$1", null, 1), new DataSeriesValues('String', "'{$sh}'!\$C\$1", null, 1)],
                        [new DataSeriesValues('String', "'{$sh}'!\$A\$2:\$A\${$n}", null, $n - 1)],
                        [new DataSeriesValues('Number', "'{$sh}'!\$B\$2:\$B\${$n}", null, $n - 1), new DataSeriesValues('Number', "'{$sh}'!\$C\$2:\$C\${$n}", null, $n - 1)])]));
                $chart->setTopLeftPosition('D5')->setBottomRightPosition('N22');
                $summary->addChart($chart);
            }
            if ($table['name'] === 'Portfolio by status' && isset($sheetOf[$i]) && count($table['rows']) > 0) {
                $sh = $sheetOf[$i];
                $n = count($table['rows']) + 1;
                $chart = new Chart('portfolio', new Title('Portfolio by status'), new Legend(Legend::POSITION_BOTTOM, null, false),
                    new PlotArea(null, [new DataSeries(DataSeries::TYPE_BARCHART, DataSeries::GROUPING_CLUSTERED, [0],
                        [new DataSeriesValues('String', "'{$sh}'!\$B\$1", null, 1)],
                        [new DataSeriesValues('String', "'{$sh}'!\$A\$2:\$A\${$n}", null, $n - 1)],
                        [new DataSeriesValues('Number', "'{$sh}'!\$B\$2:\$B\${$n}", null, $n - 1)])]));
                $chart->setTopLeftPosition('D24')->setBottomRightPosition('N40');
                $summary->addChart($chart);
            }
        }

        $foot = max($r + 2, 42);
        $summary->setCellValue("A{$foot}", $letterhead['company_name'])->getStyle("A{$foot}")->getFont()->setBold(true)->getColor()->setRGB('15803D');
        $summary->setCellValue('A'.($foot + 1), $letterhead['address']);
        $summary->setCellValue('A'.($foot + 2), $letterhead['phone'].' | Web: '.$letterhead['web']);
        $summary->setShowGridlines(false);
        $book->setActiveSheetIndex(0);

        $writer = new Xlsx($book);
        $writer->setIncludeCharts(true);
        ob_start();
        $writer->save('php://output');

        return (string) ob_get_clean();
    }

    /** A valid, unique sheet name (no : \ / ? * [ ], at most 31 characters). */
    private function sheetName(string $name, array &$used): string
    {
        $base = mb_substr(trim(preg_replace('/[\\\\\\/\\?\\*\\[\\]:]+/', ' ', $name)), 0, 28) ?: 'Sheet';
        $candidate = $base;
        for ($i = 2; isset($used[$candidate]); $i++) {
            $candidate = mb_substr($base, 0, 27).' '.$i;
        }
        $used[$candidate] = true;

        return $candidate;
    }
}
