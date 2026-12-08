<?php

namespace App\Services;

use DateTimeInterface;
use Illuminate\Support\Collection;

class ReportCsvExporter
{
    public function download(string $filename, array $columns, iterable $rows)
    {
        $records = $rows instanceof Collection ? $rows : collect($rows);
        return response()->streamDownload(function () use ($columns, $records): void {
            $stream = fopen('php://output', 'wb');
            fwrite($stream, "\xEF\xBB\xBF");
            fputcsv($stream, array_map(fn ($column) => isset($column['group']) ? $column['group'].' — '.$column['label'] : $column['label'], $columns));
            foreach ($records as $row) {
                $values = [];
                foreach ($columns as $column) {
                    $value = data_get($row, $column['key']);
                    if ($value instanceof DateTimeInterface) $value = $value->format('Y-m-d H:i:s');
                    $value = is_scalar($value) || $value === null ? (string) ($value ?? '') : json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                    if (preg_match('/^[\s]*[=+@\-]/u', $value)) $value = "'".$value;
                    $values[] = $value;
                }
                fputcsv($stream, $values);
            }
            fclose($stream);
        }, $filename, ['Content-Type' => 'text/csv; charset=UTF-8', 'Cache-Control' => 'private, no-store']);
    }
}
