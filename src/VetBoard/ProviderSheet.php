<?php

declare(strict_types=1);

namespace VetBoard;

use PhpOffice\PhpSpreadsheet\Reader\Xlsx;
use ZipArchive;

/**
 * Reads the provider's cleaned attendance sheet: one row per member per day.
 *
 * The file comes from outside, so it is checked before it is opened and only the columns needed are
 * read. Names, emails and phone numbers are never read. Nothing is written to disk and formulas are
 * never calculated.
 */
final class ProviderSheet
{
    public const MAX_BYTES        = 5 * 1024 * 1024;
    public const MAX_ROWS         = 5000;
    private const MAX_UNPACKED    = 50 * 1024 * 1024;
    private const MAX_ZIP_ENTRIES = 200;
    private const HEADER_SEARCH   = 15;

    /**
     * @return array{code: string, rows: list<array{row: int, ref: string, day: int, points: float}>, rejected: list<array{row: int, reason: string}>}
     * @throws ProviderSheetException
     */
    public static function parse(string $path, string $clientName): array
    {
        $extension = strtolower(pathinfo($clientName, PATHINFO_EXTENSION));
        if (!in_array($extension, ['xlsx', 'csv'], true)) {
            throw new ProviderSheetException('Upload an .xlsx or .csv file.');
        }

        $size = filesize($path);
        if ($size === false || $size === 0) {
            throw new ProviderSheetException('The file is empty.');
        }
        if ($size > self::MAX_BYTES) {
            throw new ProviderSheetException('The file is larger than 5 MB.');
        }

        $grid = $extension === 'xlsx' ? self::readXlsx($path) : self::readCsv($path);

        return self::extract($grid);
    }

    /** @return list<list<string>> */
    private static function readXlsx(string $path): array
    {
        $head = (string) file_get_contents($path, false, null, 0, 4);
        if ($head !== "PK\x03\x04") {
            throw new ProviderSheetException('This is not a real Excel file.');
        }

        self::inspectArchive($path);

        try {
            $reader = new Xlsx();
            $reader->setReadDataOnly(true);
            $reader->setReadEmptyCells(false);

            $info = $reader->listWorksheetInfo($path);
            if ($info === [] || (int) $info[0]['totalRows'] > self::MAX_ROWS + self::HEADER_SEARCH) {
                throw new ProviderSheetException('The sheet has more than ' . self::MAX_ROWS . ' rows.');
            }

            $reader->setLoadSheetsOnly([$info[0]['worksheetName']]);
            $sheet = $reader->load($path)->getSheet(0);
            $raw   = $sheet->toArray(null, false, false, false);
        } catch (ProviderSheetException $e) {
            throw $e;
        } catch (\Throwable $e) {
            error_log('Provider sheet could not be read: ' . $e->getMessage());
            throw new ProviderSheetException('The Excel file could not be read.');
        }

        return array_map(
            static fn(array $row): array => array_map([self::class, 'cellText'], $row),
            $raw
        );
    }

    /** Refuses archives that are unusually large when unpacked, or that carry macros or links to other files. */
    private static function inspectArchive(string $path): void
    {
        $zip = new ZipArchive();
        if ($zip->open($path, ZipArchive::RDONLY) !== true) {
            throw new ProviderSheetException('This is not a real Excel file.');
        }

        try {
            if ($zip->numFiles < 1 || $zip->numFiles > self::MAX_ZIP_ENTRIES) {
                throw new ProviderSheetException('This is not a normal Excel file.');
            }

            $unpacked = 0;
            $names    = [];
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $stat = $zip->statIndex($i);
                if ($stat === false) {
                    throw new ProviderSheetException('This is not a normal Excel file.');
                }

                $name      = (string) $stat['name'];
                $names[]   = $name;
                $unpacked += (int) $stat['size'];

                if (str_contains($name, '..') || str_starts_with($name, '/') || str_contains($name, '\\')) {
                    throw new ProviderSheetException('This is not a normal Excel file.');
                }
                if (preg_match('~vbaProject|externalLinks/|activeX|embeddings/~i', $name)) {
                    throw new ProviderSheetException('The file contains macros or links to other files. Save a plain copy and upload that.');
                }
            }

            if ($unpacked > self::MAX_UNPACKED) {
                throw new ProviderSheetException('The file is too large once opened.');
            }
            if (!in_array('[Content_Types].xml', $names, true) || !in_array('xl/workbook.xml', $names, true)) {
                throw new ProviderSheetException('This is not a real Excel file.');
            }
        } finally {
            $zip->close();
        }
    }

    /** @return list<list<string>> */
    private static function readCsv(string $path): array
    {
        $sample = (string) file_get_contents($path, false, null, 0, 8192);
        if (str_contains($sample, "\0") || !mb_check_encoding($sample, 'UTF-8')) {
            throw new ProviderSheetException('This is not a plain text CSV file.');
        }

        $handle = fopen($path, 'rb');
        if ($handle === false) {
            throw new ProviderSheetException('The file could not be read.');
        }

        $grid = [];
        try {
            while (($row = fgetcsv($handle, 4096, ',', '"', '')) !== false) {
                if (count($grid) > self::MAX_ROWS + self::HEADER_SEARCH) {
                    throw new ProviderSheetException('The sheet has more than ' . self::MAX_ROWS . ' rows.');
                }
                $grid[] = array_map(static fn($c): string => self::cellText($c), $row);
            }
        } finally {
            fclose($handle);
        }

        if ($grid !== []) {
            $grid[0][0] = (string) preg_replace('/^\xEF\xBB\xBF/', '', $grid[0][0]);
        }

        return $grid;
    }

    private static function cellText(mixed $value): string
    {
        if ($value === null || is_bool($value)) {
            return '';
        }
        if (is_float($value) && floor($value) === $value && abs($value) < 1e12) {
            return (string) (int) $value;
        }

        $text = trim((string) $value);

        return (string) preg_replace('/[\x00-\x1F\x7F]/u', '', $text);
    }

    /**
     * @param list<list<string>> $grid
     * @return array{code: string, rows: list<array{row: int, ref: string, day: int, points: float}>, rejected: list<array{row: int, reason: string}>}
     */
    private static function extract(array $grid): array
    {
        $columns   = null;
        $headerRow = 0;

        foreach (array_slice($grid, 0, self::HEADER_SEARCH, true) as $i => $row) {
            $map = [];
            foreach ($row as $col => $label) {
                $key = strtolower((string) preg_replace('/\s+/', ' ', trim($label)));
                if (in_array($key, ['registration number', 'day', 'member number', 'points'], true)) {
                    $map[$key] = $col;
                }
            }
            if (count($map) === 4) {
                $columns   = $map;
                $headerRow = $i;
                break;
            }
        }

        if ($columns === null) {
            throw new ProviderSheetException('The columns were not found. The sheet needs: Registration Number, Day, Member Number and Points.');
        }

        $rows     = [];
        $rejected = [];
        $codes    = [];

        for ($i = $headerRow + 1, $n = count($grid); $i < $n; $i++) {
            $line   = $grid[$i];
            $rowNo  = $i + 1;
            $ref    = mb_substr($line[$columns['member number']] ?? '', 0, 40);
            $dayRaw = $line[$columns['day']] ?? '';
            $ptsRaw = $line[$columns['points']] ?? '';
            $code   = strtoupper($line[$columns['registration number']] ?? '');

            if ($ref === '' && $dayRaw === '' && $ptsRaw === '') {
                continue;
            }
            if ($ref === '') {
                $rejected[] = ['row' => $rowNo, 'reason' => 'No member number'];
                continue;
            }
            if (!preg_match('/^(?:day\s*)?(\d{1,2})$/i', $dayRaw, $m) || (int) $m[1] < 1) {
                $rejected[] = ['row' => $rowNo, 'reason' => 'Day not recognised'];
                continue;
            }

            $tenths = is_numeric($ptsRaw) ? (float) $ptsRaw * 10 : null;
            if ($tenths === null || abs($tenths - round($tenths)) > 1e-6 || $tenths < 0 || $tenths > Points::DAILY_CAP_TENTHS) {
                $rejected[] = ['row' => $rowNo, 'reason' => 'Points must be between 0 and ' . Points::DAILY_CAP];
                continue;
            }

            $codes[$code] = true;
            $rows[]       = ['row' => $rowNo, 'ref' => $ref, 'day' => (int) $m[1], 'points' => round($tenths) / 10];

            if (count($rows) > self::MAX_ROWS) {
                throw new ProviderSheetException('The sheet has more than ' . self::MAX_ROWS . ' rows.');
            }
        }

        if ($rows === []) {
            throw new ProviderSheetException('No usable rows were found in the sheet.');
        }
        if (count($codes) !== 1 || (string) array_key_first($codes) === '') {
            throw new ProviderSheetException('The Registration Number column must hold one activity number on every row.');
        }

        return ['code' => (string) array_key_first($codes), 'rows' => $rows, 'rejected' => $rejected];
    }
}
