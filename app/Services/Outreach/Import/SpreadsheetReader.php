<?php

namespace App\Services\Outreach\Import;

use RuntimeException;
use XMLReader;
use ZipArchive;

/**
 * Streams the rows of an .xlsx (first worksheet) or .csv file as plain string arrays, one row at
 * a time, so a large file never sits in memory. No dependency: .xlsx is a zip of XML parts read
 * with XMLReader. Formulas yield their cached value; dates come through as Excel serial numbers
 * (no contact field is a date). Empty rows are skipped.
 */
class SpreadsheetReader
{
    /** @return \Generator<int, array<int, string>> row number (1-based) => cells */
    public function rows(string $path, string $type): \Generator
    {
        return $type === 'xlsx' ? $this->xlsx($path) : $this->csv($path);
    }

    // ── CSV ──────────────────────────────────────────────────────────────────

    private function csv(string $path): \Generator
    {
        $handle = @fopen($path, 'rb');
        if (! $handle) {
            throw new RuntimeException('unreadable');
        }
        try {
            $first = (string) fgets($handle);
            $delimiter = $this->delimiter($first);
            rewind($handle);
            $number = 0;
            while (($cells = fgetcsv($handle, null, $delimiter, '"', '')) !== false) {
                $number++;
                if ($number === 1 && isset($cells[0])) {
                    $cells[0] = preg_replace('/^\xEF\xBB\xBF/', '', (string) $cells[0]); // UTF-8 BOM
                }
                $cells = array_map(fn ($c) => $this->utf8((string) $c), $cells);
                if (implode('', array_map('trim', $cells)) === '') {
                    continue;
                }
                yield $number => $cells;
            }
        } finally {
            fclose($handle);
        }
    }

    private function delimiter(string $line): string
    {
        $counts = [',' => substr_count($line, ','), ';' => substr_count($line, ';'), "\t" => substr_count($line, "\t")];
        arsort($counts);

        return (string) array_key_first($counts);
    }

    /** Excel on Arabic Windows saves CSV as Windows-1256; anything else not UTF-8 as Latin-1. */
    private function utf8(string $value): string
    {
        if ($value === '' || mb_check_encoding($value, 'UTF-8')) {
            return $value;
        }
        $converted = @iconv('Windows-1256', 'UTF-8//IGNORE', $value);

        return $converted !== false && $converted !== '' ? $converted : mb_convert_encoding($value, 'UTF-8', 'ISO-8859-1');
    }

    // ── XLSX ─────────────────────────────────────────────────────────────────

    private function xlsx(string $path): \Generator
    {
        $zip = new ZipArchive;
        if ($zip->open($path) !== true) {
            throw new RuntimeException('not_xlsx');
        }
        $sheet = $this->firstSheet($zip);
        $strings = $this->sharedStrings($zip);
        $zip->close();
        if ($sheet === null) {
            throw new RuntimeException('not_xlsx');
        }

        $xml = new XMLReader;
        if (! $xml->open('zip://'.$path.'#'.$sheet, null, LIBXML_NONET | LIBXML_COMPACT)) {
            throw new RuntimeException('not_xlsx');
        }
        try {
            $row = null;
            $number = 0;
            $column = 0;
            $type = null;
            $value = null;
            while (@$xml->read()) {
                if ($xml->nodeType === XMLReader::ELEMENT) {
                    switch ($xml->localName) {
                        case 'row':
                            $number = (int) ($xml->getAttribute('r') ?: $number + 1);
                            $row = [];
                            $column = -1;
                            if ($xml->isEmptyElement) {
                                $row = null;
                            }
                            break;
                        case 'c':
                            $ref = (string) $xml->getAttribute('r');
                            $column = $ref !== '' ? $this->columnIndex($ref) : $column + 1;
                            $type = $xml->getAttribute('t');
                            $value = null;
                            if ($xml->isEmptyElement && $row !== null) {
                                $row[$column] = '';
                            }
                            break;
                        case 'v':
                            $value = $xml->readString();
                            break;
                        case 't': // inline string (<is><t>…</t></is>), possibly several rich-text runs
                            if ($type === 'inlineStr') {
                                $value = ($value ?? '').$xml->readString();
                            }
                            break;
                    }
                } elseif ($xml->nodeType === XMLReader::END_ELEMENT) {
                    if ($xml->localName === 'c' && $row !== null) {
                        $row[$column] = $type === 's' ? ($strings[(int) $value] ?? '') : ($type === 'b' ? ((string) $value === '1' ? 'TRUE' : 'FALSE') : (string) ($value ?? ''));
                    } elseif ($xml->localName === 'row' && $row !== null) {
                        if (implode('', array_map('trim', $row)) !== '') {
                            $max = max(array_keys($row));
                            $cells = [];
                            for ($i = 0; $i <= $max; $i++) {
                                $cells[$i] = (string) ($row[$i] ?? '');
                            }
                            yield $number => $cells;
                        }
                        $row = null;
                    }
                }
            }
        } finally {
            $xml->close();
        }
    }

    /** "AB12" → 27 (zero-based column). */
    private function columnIndex(string $ref): int
    {
        $letters = strtoupper(preg_replace('/\d+/', '', $ref));
        $index = 0;
        foreach (str_split($letters) as $letter) {
            $index = $index * 26 + (ord($letter) - 64);
        }

        return max(0, $index - 1);
    }

    /** Path of the workbook's first worksheet, from workbook.xml + its relationships. */
    private function firstSheet(ZipArchive $zip): ?string
    {
        $workbook = $zip->getFromName('xl/workbook.xml');
        $rels = $zip->getFromName('xl/_rels/workbook.xml.rels');
        if ($workbook && $rels && preg_match('/<(?:\w+:)?sheet\b[^>]*\br:id="([^"]+)"/', $workbook, $sheet)
            && preg_match('/<Relationship\b[^>]*Id="'.preg_quote($sheet[1], '/').'"[^>]*>/', $rels, $rel)
            && preg_match('/Target="([^"]+)"/', $rel[0], $target)) {
            $path = ltrim($target[1], '/');
            $path = str_starts_with($path, 'xl/') ? $path : 'xl/'.$path;
            if ($zip->locateName($path) !== false) {
                return $path;
            }
        }

        return $zip->locateName('xl/worksheets/sheet1.xml') !== false ? 'xl/worksheets/sheet1.xml' : null;
    }

    /** @return array<int, string> */
    private function sharedStrings(ZipArchive $zip): array
    {
        $xmlString = $zip->getFromName('xl/sharedStrings.xml');
        if ($xmlString === false) {
            return [];
        }
        $xml = new XMLReader;
        $xml->XML($xmlString, null, LIBXML_NONET | LIBXML_COMPACT);
        $strings = [];
        $current = null;
        $inPhonetic = false;
        while (@$xml->read()) {
            if ($xml->nodeType === XMLReader::ELEMENT) {
                if ($xml->localName === 'si') {
                    $current = '';
                } elseif ($xml->localName === 'rPh') {
                    $inPhonetic = true; // phonetic hints are not part of the text
                } elseif ($xml->localName === 't' && $current !== null && ! $inPhonetic) {
                    $current .= $xml->readString();
                }
            } elseif ($xml->nodeType === XMLReader::END_ELEMENT) {
                if ($xml->localName === 'rPh') {
                    $inPhonetic = false;
                } elseif ($xml->localName === 'si') {
                    $strings[] = (string) $current;
                    $current = null;
                }
            }
        }
        $xml->close();

        return $strings;
    }
}
