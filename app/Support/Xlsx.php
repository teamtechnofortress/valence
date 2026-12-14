<?php

namespace App\Support;

use Illuminate\Http\Response;
use ZipArchive;

/**
 * A small .xlsx writer: sheets of text and numbers, bold headings, money with two decimals.
 * Text is stored as text, so a cell beginning with "=" is never run as a formula.
 * Also reads the first sheet of a file we are given.
 */
class Xlsx
{
    public const PLAIN = 0;

    public const MONEY = 1;

    public const BOLD = 2;

    public const BOLD_MONEY = 3;

    /** @param  array<string, list<list<array{0: mixed, 1?: int}>>>  $sheets  name => rows of [value, style] */
    public static function build(array $sheets): string
    {
        $path = tempnam(sys_get_temp_dir(), 'xlsx');
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::OVERWRITE);

        $names = [];
        $sheetXml = [];
        $types = $rels = $list = '';
        $n = 0;
        foreach ($sheets as $name => $rows) {
            $n++;
            $name = mb_substr(preg_replace('/[\[\]:*?\/\\\\]/', ' ', $name), 0, 31);
            while (in_array(mb_strtolower($name), $names, true)) {
                $name = mb_substr($name, 0, 28)." $n";
            }
            $names[] = mb_strtolower($name);
            $sheetXml[$n] = self::sheet($rows);
            $types .= "<Override PartName=\"/xl/worksheets/sheet{$n}.xml\" ContentType=\"application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml\"/>";
            $rels .= "<Relationship Id=\"rId{$n}\" Type=\"http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet\" Target=\"worksheets/sheet{$n}.xml\"/>";
            $list .= '<sheet name="'.self::text($name)."\" sheetId=\"{$n}\" r:id=\"rId{$n}\"/>";
        }
        $head = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>';
        $main = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';

        $zip->addFromString('[Content_Types].xml', $head.'<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            .'<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/>'
            .'<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
            .'<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>'.$types.'</Types>');
        $zip->addFromString('_rels/.rels', $head.'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            .'<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>');
        $zip->addFromString('xl/workbook.xml', $head."<workbook xmlns=\"{$main}\" xmlns:r=\"http://schemas.openxmlformats.org/officeDocument/2006/relationships\"><sheets>{$list}</sheets></workbook>");
        $zip->addFromString('xl/_rels/workbook.xml.rels', $head.'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'.$rels
            .'<Relationship Id="rId'.($n + 1).'" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/></Relationships>');
        // Number format 4 is the built-in "#,##0.00".
        $zip->addFromString('xl/styles.xml', $head."<styleSheet xmlns=\"{$main}\">"
            .'<fonts count="2"><font><sz val="11"/><name val="Calibri"/></font><font><b/><sz val="11"/><name val="Calibri"/></font></fonts>'
            .'<fills count="2"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill></fills>'
            .'<borders count="1"><border/></borders><cellStyleXfs count="1"><xf/></cellStyleXfs>'
            .'<cellXfs count="4"><xf/><xf numFmtId="4" applyNumberFormat="1"/><xf fontId="1" applyFont="1"/><xf fontId="1" numFmtId="4" applyFont="1" applyNumberFormat="1"/></cellXfs>'
            .'</styleSheet>');
        // Written last so that [Content_Types].xml comes first in the file, as Excel itself does; some checkers need that to call it .xlsx.
        foreach ($sheetXml as $i => $xml) {
            $zip->addFromString("xl/worksheets/sheet{$i}.xml", $xml);
        }
        $zip->close();

        $bytes = file_get_contents($path);
        unlink($path);

        return $bytes;
    }

    /**
     * A download of plain rows (the first row is the heading). Numbers in text form become real numbers,
     * except those with a leading zero, such as phone numbers and codes.
     *
     * @param  list<list<mixed>>  $rows
     */
    public static function download(string $name, array $rows): Response
    {
        $sheet = [];
        foreach (array_values($rows) as $r => $row) {
            $sheet[] = array_map(function ($cell) use ($r) {
                if (is_string($cell) && preg_match('/^-?(0|[1-9]\d{0,14})(\.\d+)?$/', $cell)) {
                    $cell = str_contains($cell, '.') ? (float) $cell : (int) $cell;
                }

                return [$cell, $r === 0 ? self::BOLD : self::PLAIN];
            }, array_values($row));
        }

        return response(self::build(['Sheet1' => $sheet]), 200, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => 'attachment; filename="'.$name.'"',
        ]);
    }

    /** The first sheet as [row number => [column letters => value]]. Formulas give their saved result. */
    public static function read(string $file): array
    {
        $zip = new ZipArchive;
        if (! is_file($file) || $zip->open($file) !== true || ($sheet = $zip->getFromName('xl/worksheets/sheet1.xml')) === false) {
            throw new \RuntimeException("Cannot read {$file} as an Excel file.");
        }
        $text = fn (\SimpleXMLElement $node) => implode('', array_map('strval', $node->xpath('.//*[local-name()="t"]')));
        $shared = [];
        if (($xml = $zip->getFromName('xl/sharedStrings.xml')) !== false) {
            foreach (simplexml_load_string($xml)->si as $si) {
                $shared[] = $text($si);
            }
        }
        $cells = [];
        foreach (simplexml_load_string($sheet)->sheetData->row as $row) {
            foreach ($row->c as $c) {
                preg_match('/^([A-Z]+)(\d+)$/', (string) $c['r'], $at);
                $cells[(int) $at[2]][$at[1]] = match ((string) $c['t']) {
                    's' => $shared[(int) $c->v] ?? '',
                    'inlineStr' => $text($c),
                    default => (string) $c->v,
                };
            }
        }
        $zip->close();

        return $cells;
    }

    private static function sheet(array $rows): string
    {
        $widths = [];
        $data = '';
        foreach (array_values($rows) as $r => $row) {
            $cells = '';
            foreach (array_values($row) as $c => $cell) {
                [$value, $style] = $cell + [1 => self::PLAIN];
                if ($value === null || $value === '') {
                    continue;
                }
                $ref = self::column($c).($r + 1);
                $widths[$c] = max($widths[$c] ?? 10, min(60, mb_strlen((string) $value) + 4));
                $cells .= is_int($value) || is_float($value)
                    ? "<c r=\"{$ref}\" s=\"{$style}\"><v>{$value}</v></c>"
                    : "<c r=\"{$ref}\" s=\"{$style}\" t=\"inlineStr\"><is><t xml:space=\"preserve\">".self::text((string) $value).'</t></is></c>';
            }
            $data .= '<row r="'.($r + 1)."\">{$cells}</row>";
        }
        ksort($widths);
        $cols = '';
        foreach ($widths as $c => $width) {
            $cols .= '<col min="'.($c + 1).'" max="'.($c + 1)."\" width=\"{$width}\" customWidth=\"1\"/>";
        }

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            .($cols ? "<cols>{$cols}</cols>" : '')."<sheetData>{$data}</sheetData></worksheet>";
    }

    /** 0 → A, 26 → AA */
    private static function column(int $index): string
    {
        $name = '';
        for ($n = $index; $n >= 0; $n = intdiv($n, 26) - 1) {
            $name = chr(65 + $n % 26).$name;
        }

        return $name;
    }

    private static function text(string $value): string
    {
        // Control characters are not allowed in XML at all.
        return htmlspecialchars(preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', $value), ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }
}
