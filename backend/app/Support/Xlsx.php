<?php

namespace App\Support;

use RuntimeException;
use ZipArchive;

/**
 * Minimal .xlsx reader/writer with only PHP's zip + SimpleXML (no spreadsheet dependency).
 * Reads the first sheet of files saved by Excel, LibreOffice, Numbers or Google Sheets (shared and inline strings).
 * Writes text as inline strings, so a value like "=…" is never a formula when the file is opened.
 */
class Xlsx
{
    private const MAX_XML = 20_000_000; // uncompressed bytes per part: refuses zip bombs

    /** @return list<array<string,string>> non-empty rows of the first sheet, keyed by column letter */
    public static function filas(string $path): array
    {
        $zip = new ZipArchive();
        if ($zip->open($path) !== true) {
            throw new RuntimeException('El archivo no es un Excel (.xlsx) válido.');
        }
        $xml = fn (string $s) => simplexml_load_string($s, options: LIBXML_NONET | LIBXML_COMPACT)
            ?: throw new RuntimeException('El archivo Excel está dañado.');
        try {
            $leer = function (string $name) use ($zip): ?string {
                $stat = $zip->statName($name);
                if ($stat === false) {
                    return null;
                }
                if ($stat['size'] > self::MAX_XML) {
                    throw new RuntimeException('El archivo es demasiado grande.');
                }

                return (string) $zip->getFromName($name);
            };
            $shared = [];
            if ($s = $leer('xl/sharedStrings.xml')) {
                foreach ($xml($s)->si as $si) {
                    $shared[] = implode('', array_map('strval', $si->xpath('.//*[local-name()="t"]') ?: []));
                }
            }
            $sheet = $leer(self::primeraHoja($leer, $xml)) ?? throw new RuntimeException('El archivo no tiene hojas.');
        } finally {
            $zip->close();
        }

        $rows = [];
        foreach ($xml($sheet)->sheetData->row ?? [] as $row) {
            $r = [];
            foreach ($row->c as $c) {
                $col = preg_replace('/\d+/', '', (string) $c['r']);
                $r[$col] = match ((string) $c['t']) {
                    's' => $shared[(int) $c->v] ?? '',
                    'inlineStr' => implode('', array_map('strval', $c->is->xpath('.//*[local-name()="t"]') ?: [])),
                    default => (string) $c->v,
                };
            }
            if (array_filter($r, fn ($v) => trim($v) !== '')) {
                $rows[] = $r;
            }
        }

        return $rows;
    }

    /** First sheet in workbook order (its file is not always sheet1.xml). */
    private static function primeraHoja(callable $leer, callable $xml): string
    {
        $wb = $leer('xl/workbook.xml');
        $rels = $leer('xl/_rels/workbook.xml.rels');
        if ($wb && $rels) {
            $book = $xml($wb);
            $book->registerXPathNamespace('m', 'http://schemas.openxmlformats.org/spreadsheetml/2006/main');
            $first = ($book->xpath('//m:sheets/m:sheet') ?: [])[0] ?? null;
            $rid = $first ? (string) ($first->attributes('http://schemas.openxmlformats.org/officeDocument/2006/relationships')['id'] ?? '') : '';
            foreach ($xml($rels)->Relationship as $rel) {
                if ((string) $rel['Id'] === $rid) {
                    $target = ltrim((string) $rel['Target'], '/');

                    return str_starts_with($target, 'xl/') ? $target : 'xl/'.$target;
                }
            }
        }

        return 'xl/worksheets/sheet1.xml';
    }

    /**
     * @param  list<string>  $encabezados
     * @param  iterable<list<string|int|float|null>>  $filas
     * @return string the .xlsx bytes
     */
    public static function escribir(string $hoja, array $encabezados, iterable $filas): string
    {
        $esc = fn ($v) => htmlspecialchars(preg_replace('/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}]/u', '', (string) $v), ENT_XML1 | ENT_QUOTES, 'UTF-8');
        $col = function (int $i): string {
            $s = '';
            for ($i++; $i > 0; $i = intdiv($i - 1, 26)) {
                $s = chr(65 + ($i - 1) % 26).$s;
            }

            return $s;
        };
        $fila = function (int $n, array $valores, bool $negrita = false) use ($esc, $col): string {
            $celdas = '';
            foreach (array_values($valores) as $i => $v) {
                if ($v === null || $v === '') {
                    continue;
                }
                $ref = $col($i).$n;
                $celdas .= is_int($v) || is_float($v)
                    ? "<c r=\"$ref\"><v>$v</v></c>"
                    : "<c r=\"$ref\" t=\"inlineStr\"".($negrita ? ' s="1"' : '')."><is><t xml:space=\"preserve\">{$esc($v)}</t></is></c>";
            }

            return "<row r=\"$n\">$celdas</row>";
        };

        $xml = $fila(1, $encabezados, true);
        $n = 1;
        foreach ($filas as $valores) {
            $xml .= $fila(++$n, $valores);
        }
        $ancho = '<cols><col min="1" max="'.max(1, count($encabezados)).'" width="22" customWidth="1"/></cols>';
        $vista = '<sheetViews><sheetView workbookViewId="0"><pane ySplit="1" topLeftCell="A2" activePane="bottomLeft" state="frozen"/></sheetView></sheetViews>';
        $ns = 'http://schemas.openxmlformats.org';

        $tmp = tempnam(sys_get_temp_dir(), 'xlsx');
        $zip = new ZipArchive();
        $zip->open($tmp, ZipArchive::OVERWRITE);
        $zip->addFromString('[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Types xmlns="'.$ns.'/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/><Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/><Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/></Types>');
        $zip->addFromString('_rels/.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="'.$ns.'/package/2006/relationships"><Relationship Id="rId1" Type="'.$ns.'/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>');
        $zip->addFromString('xl/workbook.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><workbook xmlns="'.$ns.'/spreadsheetml/2006/main" xmlns:r="'.$ns.'/officeDocument/2006/relationships"><sheets><sheet name="'.$esc(mb_substr($hoja, 0, 31)).'" sheetId="1" r:id="rId1"/></sheets></workbook>');
        $zip->addFromString('xl/_rels/workbook.xml.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="'.$ns.'/package/2006/relationships"><Relationship Id="rId1" Type="'.$ns.'/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/><Relationship Id="rId2" Type="'.$ns.'/officeDocument/2006/relationships/styles" Target="styles.xml"/></Relationships>');
        $zip->addFromString('xl/styles.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><styleSheet xmlns="'.$ns.'/spreadsheetml/2006/main"><fonts count="2"><font><sz val="11"/><name val="Calibri"/></font><font><b/><sz val="11"/><name val="Calibri"/></font></fonts><fills count="2"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill></fills><borders count="1"><border/></borders><cellStyleXfs count="1"><xf/></cellStyleXfs><cellXfs count="2"><xf/><xf fontId="1" applyFont="1"/></cellXfs></styleSheet>');
        $zip->addFromString('xl/worksheets/sheet1.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><worksheet xmlns="'.$ns.'/spreadsheetml/2006/main">'.$vista.$ancho.'<sheetData>'.$xml.'</sheetData></worksheet>');
        $zip->close();
        $bytes = (string) file_get_contents($tmp);
        @unlink($tmp);

        return $bytes;
    }
}
