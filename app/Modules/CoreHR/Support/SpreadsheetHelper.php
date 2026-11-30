<?php

declare(strict_types=1);

namespace App\Modules\CoreHR\Support;

use App\Shared\Exceptions\DomainException;
use Carbon\CarbonImmutable;
use SimpleXMLElement;
use ZipArchive;

/**
 * Dependency-free native CSV & OOXML (.xlsx) reader/writer using PHP ZipArchive & SimpleXML.
 */
final class SpreadsheetHelper
{
    /**
     * Parse an uploaded .csv or .xlsx file into normalized keyed rows.
     *
     * @return list<array{row_number: int, data: array<string, string>}>
     */
    public static function parse(string $filePath, string $extension): array
    {
        $ext = strtolower(trim($extension));

        if ($ext === 'xlsx') {
            return self::parseXlsx($filePath);
        }

        if (in_array($ext, ['csv', 'txt'], true)) {
            return self::parseCsv($filePath);
        }

        throw new DomainException("Format berkas .{$ext} tidak didukung. Gunakan file .xlsx atau .csv.");
    }

    /**
     * Parse common date strings (YYYY-MM-DD, DD/MM/YYYY, DD-MM-YYYY) or Excel serial numbers.
     */
    public static function normalizeDate(?string $raw): ?string
    {
        if ($raw === null) {
            return null;
        }

        $value = trim($raw);
        if ($value === '') {
            return null;
        }

        // Excel numeric serial date (days since 1899-12-30)
        if (is_numeric($value)) {
            $serial = (float) $value;
            if ($serial >= 1000 && $serial <= 100000) {
                return CarbonImmutable::create(1899, 12, 30, 0, 0, 0)
                    ->addDays((int) floor($serial))
                    ->toDateString();
            }
        }

        foreach (['Y-m-d', 'd/m/Y', 'd-m-Y', 'Y/m/d', 'j/n/Y', 'j-n-Y'] as $format) {
            try {
                $parsed = CarbonImmutable::createFromFormat('!'.$format, $value);
                if ($parsed !== false) {
                    return $parsed->toDateString();
                }
            } catch (\Throwable) {
                // Try next format
            }
        }

        try {
            return CarbonImmutable::parse($value)->toDateString();
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Generate a clean minimal valid .xlsx OOXML archive binary string.
     *
     * @param  list<string>  $headers
     * @param  list<list<string>>  $rows
     */
    public static function buildXlsxBinary(array $headers, array $rows): string
    {
        $allRows = array_merge([$headers], $rows);

        $sheetRowsXml = '';
        foreach ($allRows as $rowIdx => $cells) {
            $excelRow = $rowIdx + 1;
            $sheetRowsXml .= "<row r=\"{$excelRow}\">";
            foreach ($cells as $colIdx => $cellValue) {
                $colRef = self::columnIndexToLetters($colIdx).$excelRow;
                $escaped = htmlspecialchars((string) $cellValue, ENT_XML1 | ENT_QUOTES, 'UTF-8');
                $sheetRowsXml .= "<c r=\"{$colRef}\" t=\"inlineStr\"><is><t>{$escaped}</t></is></c>";
            }
            $sheetRowsXml .= '</row>';
        }

        $worksheetXml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            ."<sheetData>{$sheetRowsXml}</sheetData>"
            .'</worksheet>';

        $contentTypesXml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            .'<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            .'<Default Extension="xml" ContentType="application/xml"/>'
            .'<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
            .'<Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'
            .'</Types>';

        $relsXml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            .'<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
            .'</Relationships>';

        $workbookXml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" '
            .'xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            .'<sheets><sheet name="Template Karyawan" sheetId="1" r:id="rId1"/></sheets>'
            .'</workbook>';

        $workbookRelsXml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            .'<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>'
            .'</Relationships>';

        $tempPath = tempnam(sys_get_temp_dir(), 'hris_xlsx_');
        if ($tempPath === false) {
            throw new DomainException('Gagal membuat berkas sementara XLSX.');
        }

        $zip = new ZipArchive;
        if ($zip->open($tempPath, ZipArchive::OVERWRITE | ZipArchive::CREATE) !== true) {
            @unlink($tempPath);
            throw new DomainException('Gagal menulis arsip XLSX.');
        }

        $zip->addFromString('[Content_Types].xml', $contentTypesXml);
        $zip->addFromString('_rels/.rels', $relsXml);
        $zip->addFromString('xl/workbook.xml', $workbookXml);
        $zip->addFromString('xl/_rels/workbook.xml.rels', $workbookRelsXml);
        $zip->addFromString('xl/worksheets/sheet1.xml', $worksheetXml);
        $zip->close();

        $binary = (string) file_get_contents($tempPath);
        @unlink($tempPath);

        return $binary;
    }

    /**
     * @return list<array{row_number: int, data: array<string, string>}>
     */
    private static function parseCsv(string $filePath): array
    {
        $handle = fopen($filePath, 'rb');
        if ($handle === false) {
            throw new DomainException('Gagal membaca file CSV yang diunggah.');
        }

        $firstLine = fgets($handle);
        if ($firstLine === false) {
            fclose($handle);
            throw new DomainException('File CSV kosong.');
        }

        $firstLineClean = preg_replace('/^\xEF\xBB\xBF/', '', $firstLine) ?? $firstLine;
        $delimiter = substr_count($firstLineClean, ';') > substr_count($firstLineClean, ',') ? ';' : ',';
        rewind($handle);

        $headers = [];
        $rows = [];
        $lineNumber = 0;

        while (($raw = fgetcsv($handle, 0, $delimiter)) !== false) {
            $lineNumber++;
            if ($lineNumber === 1) {
                $raw[0] = preg_replace('/^\xEF\xBB\xBF/', '', (string) ($raw[0] ?? '')) ?? '';
                $headers = array_map(static fn (mixed $h): string => self::normalizeHeader((string) $h), $raw);
                continue;
            }

            $trimmedCells = array_map(static fn (mixed $v): string => trim((string) ($v ?? '')), $raw);
            if (implode('', $trimmedCells) === '') {
                continue;
            }

            $assoc = [];
            foreach ($headers as $idx => $key) {
                if ($key === '') {
                    continue;
                }
                $assoc[$key] = $trimmedCells[$idx] ?? '';
            }

            $rows[] = ['row_number' => $lineNumber, 'data' => $assoc];
        }

        fclose($handle);

        return $rows;
    }

    /**
     * @return list<array{row_number: int, data: array<string, string>}>
     */
    private static function parseXlsx(string $filePath): array
    {
        $zip = new ZipArchive;
        if ($zip->open($filePath) !== true) {
            throw new DomainException('File .xlsx tidak valid atau rusak.');
        }

        $sharedStrings = [];
        $sharedXmlStr = $zip->getFromName('xl/sharedStrings.xml');
        if (is_string($sharedXmlStr)) {
            $sst = @simplexml_load_string($sharedXmlStr);
            if ($sst instanceof SimpleXMLElement) {
                foreach ($sst->si as $si) {
                    if (isset($si->t)) {
                        $sharedStrings[] = trim((string) $si->t);
                    } else {
                        $text = '';
                        foreach ($si->r as $run) {
                            $text .= (string) ($run->t ?? '');
                        }
                        $sharedStrings[] = trim($text);
                    }
                }
            }
        }

        $sheetPath = self::resolveFirstSheetPath($zip);
        $sheetXmlStr = $zip->getFromName($sheetPath);
        $zip->close();

        if (! is_string($sheetXmlStr)) {
            throw new DomainException('Worksheet tidak ditemukan di dalam file Excel.');
        }

        $sheetXml = @simplexml_load_string($sheetXmlStr);
        if (! $sheetXml instanceof SimpleXMLElement || ! isset($sheetXml->sheetData->row)) {
            throw new DomainException('Data baris tidak ditemukan pada worksheet Excel.');
        }

        $headers = [];
        $rows = [];
        $isFirst = true;

        foreach ($sheetXml->sheetData->row as $rowNode) {
            $rowNumber = (int) ($rowNode['r'] ?? 0);
            $rowCells = [];

            foreach ($rowNode->c as $cellNode) {
                $ref = (string) ($cellNode['r'] ?? '');
                $colLetters = preg_replace('/\d+/', '', $ref) ?? '';
                $colIdx = $colLetters !== '' ? self::lettersToColumnIndex($colLetters) : count($rowCells);
                $type = (string) ($cellNode['t'] ?? '');

                $value = '';
                if ($type === 's') {
                    $idx = (int) ($cellNode->v ?? 0);
                    $value = $sharedStrings[$idx] ?? '';
                } elseif ($type === 'inlineStr') {
                    $value = (string) ($cellNode->is->t ?? '');
                } else {
                    $value = (string) ($cellNode->v ?? '');
                }

                $rowCells[$colIdx] = trim($value);
            }

            if (empty($rowCells) || implode('', $rowCells) === '') {
                continue;
            }

            if ($isFirst) {
                $isFirst = false;
                $maxIdx = max(array_keys($rowCells));
                for ($i = 0; $i <= $maxIdx; $i++) {
                    $headers[$i] = self::normalizeHeader($rowCells[$i] ?? '');
                }
                continue;
            }

            $assoc = [];
            foreach ($headers as $idx => $key) {
                if ($key === '') {
                    continue;
                }
                $assoc[$key] = trim((string) ($rowCells[$idx] ?? ''));
            }

            $rows[] = ['row_number' => $rowNumber > 0 ? $rowNumber : count($rows) + 2, 'data' => $assoc];
        }

        return $rows;
    }

    private static function resolveFirstSheetPath(ZipArchive $zip): string
    {
        if ($zip->locateName('xl/worksheets/sheet1.xml') !== false) {
            return 'xl/worksheets/sheet1.xml';
        }

        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = $zip->getNameIndex($i);
            if (is_string($name) && preg_match('#^xl/worksheets/sheet\d+\.xml$#', $name) === 1) {
                return $name;
            }
        }

        throw new DomainException('Tidak ada worksheet Excel yang valid.');
    }

    private static function normalizeHeader(string $header): string
    {
        $clean = strtolower(trim($header));
        $clean = preg_replace('/\s+/', '_', $clean) ?? $clean;

        return trim($clean, "_ \t\n\r\0\x0B");
    }

    private static function columnIndexToLetters(int $index): string
    {
        $letters = '';
        $num = $index + 1;
        while ($num > 0) {
            $mod = ($num - 1) % 26;
            $letters = chr(65 + $mod).$letters;
            $num = intdiv($num - 1, 26);
        }

        return $letters;
    }

    private static function lettersToColumnIndex(string $letters): int
    {
        $letters = strtoupper($letters);
        $index = 0;
        for ($i = 0, $len = strlen($letters); $i < $len; $i++) {
            $index = $index * 26 + (ord($letters[$i]) - 64);
        }

        return max(0, $index - 1);
    }
}
