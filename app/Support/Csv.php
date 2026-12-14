<?php

namespace App\Support;

/** Reading uploaded CSV files and writing downloads, shared by the import/export screens. */
class Csv
{
    /** @return array{0: string[], 1: array[]} lower-cased headers, and rows keyed by them (with `_line`). */
    public static function read(string $path): array
    {
        $header = [];
        $rows = [];
        if (self::isExcel($path)) {
            return self::readExcel($path);
        }
        if (($handle = fopen($path, 'r')) === false) {
            return [$header, $rows];
        }
        $line = 0;
        while (($cells = fgetcsv($handle, escape: '')) !== false) {
            $line++;
            if ($cells === [null]) {
                continue;
            }
            // Excel on Windows often saves "CSV" in its own encoding; store everything as UTF-8.
            $cells = array_map(fn ($c) => mb_check_encoding((string) $c, 'UTF-8') ? (string) $c : mb_convert_encoding((string) $c, 'UTF-8', 'Windows-1252'), $cells);
            if ($header === []) {
                $cells[0] = preg_replace('/^\xEF\xBB\xBF/', '', (string) $cells[0]); // Excel's byte-order mark
                $header = array_map(fn ($h) => mb_strtolower(trim((string) $h, " \t\"")), $cells);

                continue;
            }
            $row = [];
            foreach ($header as $i => $key) {
                if ($key !== '') {
                    $row[$key] = $cells[$i] ?? null;
                }
            }
            if (array_filter($row, fn ($x) => trim((string) $x) !== '')) {
                $rows[] = $row + ['_line' => $line];
            }
        }
        fclose($handle);

        return [$header, $rows];
    }

    /** An Excel (.xlsx) file is a zip, so it starts with "PK". */
    public static function isExcel(string $path): bool
    {
        $handle = @fopen($path, 'r');
        $start = $handle ? fread($handle, 2) : '';
        $handle && fclose($handle);

        return $start === 'PK';
    }

    /**
     * The first sheet of an Excel file, in the same shape read() gives for CSV. Dates and times typed
     * in Excel come as day and fraction numbers; those under a Date or Time heading are turned back into text.
     *
     * @return array{0: string[], 1: array[]}
     */
    private static function readExcel(string $path): array
    {
        try {
            $sheet = Xlsx::read($path);
        } catch (\Throwable) {
            return [[], []];
        }
        ksort($sheet);
        $header = [];
        $rows = [];
        foreach ($sheet as $line => $cells) {
            $width = max(array_map([self::class, 'columnNumber'], array_keys($cells)));
            $row = array_fill(0, $width + 1, '');
            foreach ($cells as $letters => $value) {
                $row[self::columnNumber($letters)] = (string) $value;
            }
            if ($header === []) {
                if (array_filter($row, fn ($x) => trim($x) !== '')) {
                    $header = array_map(fn ($h) => mb_strtolower(trim($h, " \t\"")), $row);
                }

                continue;
            }
            $record = [];
            foreach ($header as $i => $key) {
                if ($key === '') {
                    continue;
                }
                $value = $row[$i] ?? '';
                if (is_numeric($value) && str_contains($key, 'date') && $value >= 20000 && $value < 80000) {
                    $value = gmdate('Y-m-d', (int) round(((float) $value - 25569) * 86400));
                } elseif (is_numeric($value) && str_contains($key, 'time') && $value >= 0 && $value < 1) {
                    $value = gmdate('H:i', (int) round((float) $value * 86400));
                }
                $record[$key] = $value;
            }
            if (array_filter($record, fn ($x) => trim((string) $x) !== '')) {
                $rows[] = $record + ['_line' => $line];
            }
        }

        return [$header, $rows];
    }

    /** A → 0, AA → 26 */
    private static function columnNumber(string $letters): int
    {
        $n = 0;
        foreach (str_split($letters) as $c) {
            $n = $n * 26 + ord($c) - 64;
        }

        return $n - 1;
    }

    /** YYYY-MM-DD, or day-first (month-first only when asked) -> Y-m-d; null when it is not a real date. */
    public static function date(?string $value, bool $monthFirst = false): ?string
    {
        $value = trim((string) $value);
        if (preg_match('/^(\d{4})-(\d{1,2})-(\d{1,2})$/', $value, $m)) {
            [, $y, $mo, $d] = $m;
        } elseif (preg_match('/^(\d{1,2})[\/-](\d{1,2})[\/-](\d{4})$/', $value, $m)) {
            [, $d, $mo, $y] = $m;
            if ($monthFirst) {
                [$d, $mo] = [$mo, $d];
            }
        } else {
            return null;
        }

        return checkdate((int) $mo, (int) $d, (int) $y) ? sprintf('%04d-%02d-%02d', $y, $mo, $d) : null;
    }

    /** Stop a spreadsheet from running a text cell as a formula. */
    public static function safe(?string $value): string
    {
        $value = (string) $value;

        return preg_match('/^[=+\-@\t\r]/', $value) ? "'".$value : $value;
    }

    /** Undo safe() when a file we wrote comes back in. */
    public static function unsafe(?string $value): string
    {
        return trim(preg_replace("/^'(?=[=+\-@])/", '', trim((string) $value)));
    }
}
