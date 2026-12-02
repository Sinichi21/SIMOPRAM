<?php

namespace App\Services;

use DOMDocument;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Reader\IReadFilter;
use ZipArchive;

class FilePreviewContent
{
    /** @return string|array{sheet: ?string, rows: list<list<string>>}|null */
    public function content(string $binary, string $filename): string|array|null
    {
        $extension = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
        if (strlen($binary) > 15 * 1024 * 1024) {
            return null;
        }
        if ($extension === 'csv') {
            return $this->csvTable($binary);
        }
        if ($extension === 'xml') {
            $sample = mb_scrub(mb_strcut($binary, 0, 200000, 'UTF-8'), 'UTF-8');
            $sample = str_starts_with($sample, "\xEF\xBB\xBF") ? substr($sample, 3) : $sample;

            return trim($sample) === '' ? null : $sample;
        }

        if (! in_array($extension, ['docx', 'xls', 'xlsx'], true)) {
            return null;
        }
        $path = tempnam(sys_get_temp_dir(), 'simpram-preview-');
        if ($path === false) {
            return null;
        }
        try {
            file_put_contents($path, $binary);
            if (in_array($extension, ['docx', 'xlsx'], true)) {
                $zip = new ZipArchive;
                if ($zip->open($path) !== true) {
                    return null;
                }
                try {
                    $expandedSize = 0;
                    for ($index = 0; $index < $zip->numFiles; $index++) {
                        $expandedSize += $zip->statIndex($index)['size'];
                        if ($expandedSize > 30 * 1024 * 1024) {
                            return null;
                        }
                    }
                    if ($extension === 'docx') {
                        $xml = $zip->getFromName('word/document.xml');
                        if ($xml === false || str_contains(strtoupper($xml), '<!DOCTYPE')) {
                            return null;
                        }
                        $document = new DOMDocument;
                        if (! @$document->loadXML($xml, LIBXML_NONET)) {
                            return null;
                        }
                        $paragraphs = [];
                        foreach ($document->getElementsByTagNameNS('http://schemas.openxmlformats.org/wordprocessingml/2006/main', 'p') as $paragraph) {
                            $paragraphs[] = $paragraph->textContent;
                        }

                        return mb_substr(implode("\n\n", $paragraphs), 0, 200000);
                    }
                } finally {
                    $zip->close();
                }
            }
            $reader = IOFactory::createReader($extension === 'xlsx' ? 'Xlsx' : 'Xls');
            $reader->setReadDataOnly(true);
            $reader->setReadFilter(new class implements IReadFilter
            {
                public function readCell(string $columnAddress, int $row, string $worksheetName = ''): bool
                {
                    return $row <= 200 && Coordinate::columnIndexFromString($columnAddress) <= 52;
                }
            });
            $sheetNames = $reader->listWorksheetNames($path);
            if ($sheetNames === []) {
                return null;
            }
            $reader->setLoadSheetsOnly([$sheetNames[0]]);
            $spreadsheet = $reader->load($path);
            try {
                $sheet = $spreadsheet->getSheet(0);
                $lastRow = min(200, $sheet->getHighestDataRow());
                $lastColumn = Coordinate::stringFromColumnIndex(min(52, Coordinate::columnIndexFromString($sheet->getHighestDataColumn())));

                return $this->table($sheet->rangeToArray("A1:{$lastColumn}{$lastRow}", null, false, false), $sheetNames[0]);
            } finally {
                $spreadsheet->disconnectWorksheets();
            }
        } catch (\Throwable) {
            return null;
        } finally {
            unlink($path);
        }
    }

    /** @return array{sheet: ?string, rows: list<list<string>>}|null */
    private function csvTable(string $binary): ?array
    {
        $stream = fopen('php://temp', 'w+b');
        if ($stream === false) {
            return null;
        }

        try {
            fwrite($stream, str_starts_with($binary, "\xEF\xBB\xBF") ? substr($binary, 3) : $binary);
            $delimiter = ',';
            $mostColumns = 1;
            foreach ([',', ';', "\t"] as $candidate) {
                rewind($stream);
                $columns = count(fgetcsv($stream, separator: $candidate, escape: '') ?: []);
                if ($columns > $mostColumns) {
                    $delimiter = $candidate;
                    $mostColumns = $columns;
                }
            }

            rewind($stream);
            $rows = [];
            while (count($rows) < 200 && ($row = fgetcsv($stream, separator: $delimiter, escape: '')) !== false) {
                $rows[] = array_slice($row, 0, 52);
            }

            return $this->table($rows, null);
        } finally {
            fclose($stream);
        }
    }

    /**
     * @param  list<list<mixed>>  $rows
     * @return array{sheet: ?string, rows: list<list<string>>}|null
     */
    private function table(array $rows, ?string $sheet): ?array
    {
        if ($rows === [] || $rows === [[null]]) {
            return null;
        }

        $width = max(array_map('count', $rows));
        $remainingBytes = 200000;
        foreach ($rows as &$row) {
            foreach ($row as &$cell) {
                $value = is_bool($cell) ? ($cell ? 'TRUE' : 'FALSE') : (string) $cell;
                $cell = mb_scrub(mb_strcut($value, 0, $remainingBytes, 'UTF-8'), 'UTF-8');
                $remainingBytes = max(0, $remainingBytes - strlen($cell));
            }
            unset($cell);
            $row = array_pad($row, $width, '');
        }

        return ['sheet' => $sheet, 'rows' => $rows];
    }
}
