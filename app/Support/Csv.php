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
