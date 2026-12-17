<?php

namespace App\Services;

use Barryvdh\DomPDF\Facade\Pdf;
use Symfony\Component\HttpFoundation\Response;

class ReportPdfExporter
{
    public function download(array $report, string $filename, string $orientation = 'landscape'): Response
    {
        $logoPath = public_path('assets/lra-logo.png');
        $report['logo_data_uri'] = is_file($logoPath)
            ? 'data:image/png;base64,'.base64_encode(file_get_contents($logoPath))
            : null;
        $report['generated_at'] = now('Africa/Monrovia')->format('Y-m-d H:i T');
        $report['classification'] = 'Internal — Authorized Personnel';
        $report['orientation'] = $orientation;
        $report['kpis'] = array_map(fn (array $kpi) => [
            ...$kpi,
            'value' => $this->formatValue(
                $kpi['value'] ?? null,
                (string) ($kpi['label'] ?? ''),
                (bool) ($kpi['money'] ?? false)
            ),
        ], $report['kpis'] ?? []);
        $report['sections'] = array_map(function (array $section): array {
            $headers = array_map(fn ($header) => mb_strtolower((string) $header), $section['headers'] ?? []);
            $unitIndex = array_search('measurement unit', $headers, true);
            $section['rows'] = array_map(function (array $row) use ($section, $unitIndex): array {
                $row = array_values($row);
                $unit = $unitIndex === false ? '' : (string) ($row[$unitIndex] ?? '');

                return array_map(function ($value, $index) use ($section, $unit): mixed {
                    $label = (string) ($section['headers'][$index] ?? '');
                    if (preg_match('/target|achieved/i', $label) && preg_match('/usd|lrd|dollar|currency|money|amount|\\$/i', $unit)) {
                        $label = 'Amount';
                    }

                    return $this->formatValue($value, $label);
                }, $row, array_keys($row));
            }, $section['rows'] ?? []);
            $section['column_widths'] = $this->columnWidths(
                $section['headers'] ?? [],
                $section['rows']
            );

            return $section;
        }, $report['sections'] ?? []);

        $pdf = Pdf::setOption('isPhpEnabled', false)
            ->loadView('exports.report', $report)
            ->setPaper('a4', $orientation);
        $pdf->render();
        $canvas = $pdf->getDomPDF()->getCanvas();
        $font = $pdf->getDomPDF()->getFontMetrics()->getFont('DejaVu Sans', 'normal');
        $footer = $report['classification'].'  |  Page {PAGE_NUM} of {PAGE_COUNT}';
        $canvas->page_text(28, $canvas->get_height() - 24, $footer, $font, 8, [0.29, 0.35, 0.43]);

        return response($pdf->output())
            ->header('Content-Type', 'application/pdf')
            ->header('Content-Disposition', 'attachment; filename="'.$filename.'"');
    }

    private function formatValue(mixed $value, string $label, bool $isMoney = false): mixed
    {
        if (! is_numeric($value)) {
            return $value;
        }

        if ($isMoney || preg_match('/amount|value|due|balance|tax|collection|outstanding/i', $label)) {
            return '$'.number_format((float) $value, 2);
        }

        if (preg_match('/rate|progress|percent/i', $label)) {
            return number_format((float) $value, 1).'%';
        }

        return is_float($value) ? number_format($value, 2) : $value;
    }

    private function columnWidths(array $headers, array $rows): array
    {
        if ($headers === []) {
            return [];
        }

        $scores = [];
        foreach ($headers as $index => $header) {
            $maxLength = mb_strlen((string) $header);
            foreach (array_slice($rows, 0, 100) as $row) {
                $maxLength = max($maxLength, min(60, mb_strlen((string) ($row[$index] ?? ''))));
            }
            $scores[] = max(6, min(30, max(mb_strlen((string) $header) * 1.4, $maxLength * 0.55)));
        }

        $total = array_sum($scores);
        $widths = array_map(fn ($score) => round(($score / $total) * 100, 2), $scores);
        $widths[array_key_last($widths)] += round(100 - array_sum($widths), 2);

        return $widths;
    }
}
