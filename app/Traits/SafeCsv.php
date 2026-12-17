<?php

namespace App\Traits;

trait SafeCsv
{
    protected function writeCsvRow($stream, array $cells): void
    {
        fputcsv($stream, array_map(function ($cell): string {
            $value = is_scalar($cell) || $cell === null
                ? (string) ($cell ?? '')
                : (json_encode($cell, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '');

            return is_numeric($value) || preg_match('/^[\x00-\x20]*[=+\-@]/', $value) !== 1
                ? $value
                : "'".$value;
        }, $cells), ',', '"', '');
    }

    protected function csvDocument(array $headers, iterable $rows): string
    {
        $stream = fopen('php://temp', 'r+');
        if ($stream === false) {
            throw new \RuntimeException('Unable to create the CSV export stream.');
        }

        fwrite($stream, "\xEF\xBB\xBF");
        $this->writeCsvRow($stream, $headers);
        foreach ($rows as $row) {
            $this->writeCsvRow($stream, array_values((array) $row));
        }
        rewind($stream);
        $csv = stream_get_contents($stream);
        fclose($stream);

        if ($csv === false) {
            throw new \RuntimeException('Unable to read the completed CSV export.');
        }

        return $csv;
    }
}
