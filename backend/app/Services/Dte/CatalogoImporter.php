<?php

namespace App\Services\Dte;

use RuntimeException;

/**
 * Parses Hacienda's "Catálogos - Facturación Electrónica.xlsx" (one sheet, catalogs stacked
 * under "CAT-NNN Nombre" headers) with App\\Support\\Xlsx (PHP's zip + SimpleXML).
 *
 * The sheet has no departamento column for CAT-013 (municipio) and CAT-008 (distrito):
 *  - distrito codes restart for each departamento, in CAT-012 order → grouped by restart;
 *  - municipios are named "<DEPARTAMENTO> NORTE/SUR/…" (2024 reform) → grouped by name.
 * Both derivations are verified; on any surprise the import fails instead of guessing.
 */
class CatalogoImporter
{
    public function parse(string $xlsx): array
    {
        $rows = $this->rows($xlsx);

        $cats = [];
        $title = null;
        $current = null;
        foreach ($rows as $r) {
            $a = trim((string) ($r['A'] ?? ''));
            if (! $title && preg_match('/CAT[ÁA]LOGOS.*V\s*([\d.]+)/iu', $a, $m)) {
                $title = $m[1];
            }
            if (preg_match('/^(CAT-\d{3})\s*(.*)$/u', $a, $m)) {
                $current = $m[1];
                $cats[$current] = ['nombre' => trim($m[2]), 'items' => []];
                continue;
            }
            $b = trim((string) ($r['B'] ?? ''));
            // Data rows have a code and a value; column headers ("Código") and section rows are skipped.
            if ($current && $a !== '' && $b !== '' && ! preg_match('/^c[óo]digo$/iu', $a) && preg_match('/^[A-Z0-9.\-]{1,10}$/u', $a)) {
                $cats[$current]['items'][] = ['codigo' => $a, 'valor' => $b];
            }
        }

        if (count($cats) < 30 || ! isset($cats['CAT-008'], $cats['CAT-012'], $cats['CAT-013'], $cats['CAT-019'])) {
            throw new RuntimeException('Formato inesperado: no se encontraron los catálogos CAT-008/012/013/019.');
        }

        $this->groupDistritos($cats);
        $this->groupMunicipios($cats);

        return ['version' => $title, 'catalogos' => $cats];
    }

    private function departamentos(array $cats): array
    {
        return array_values(array_filter($cats['CAT-012']['items'], fn ($i) => $i['codigo'] !== '00'));
    }

    private function groupDistritos(array &$cats): void
    {
        $deps = $this->departamentos($cats);
        if (count($deps) !== 14) {
            throw new RuntimeException('CAT-012 debe tener 14 departamentos, tiene '.count($deps));
        }

        $seg = -1;
        $prev = null;
        foreach ($cats['CAT-008']['items'] as &$item) {
            if ($item['codigo'] === '00') {
                $item['departamento'] = '00';
                continue;
            }
            $n = (int) $item['codigo'];
            if ($prev === null || $n <= $prev) {
                $seg++;
            }
            $prev = $n;
            if (! isset($deps[$seg])) {
                throw new RuntimeException('CAT-008: más grupos de distritos que departamentos.');
            }
            $item['departamento'] = $deps[$seg]['codigo'];
        }
        unset($item);

        if ($seg !== 13) {
            throw new RuntimeException('CAT-008: se esperaban 14 grupos de distritos, hay '.($seg + 1));
        }
        $this->assertUnique($cats['CAT-008']['items'], 'CAT-008');
    }

    private function groupMunicipios(array &$cats): void
    {
        $deps = $this->departamentos($cats);
        // Longest name first so "SAN SALVADOR" never matches a shorter prefix by accident.
        usort($deps, fn ($x, $y) => mb_strlen($y['valor']) <=> mb_strlen($x['valor']));

        foreach ($cats['CAT-013']['items'] as &$item) {
            if ($item['codigo'] === '00') {
                $item['departamento'] = '00';
                continue;
            }
            $name = self::norm($item['valor']);
            foreach ($deps as $d) {
                if (str_starts_with($name, self::norm($d['valor']).' ')) {
                    $item['departamento'] = $d['codigo'];
                    break;
                }
            }
            if (! isset($item['departamento'])) {
                throw new RuntimeException("CAT-013: no se pudo asignar departamento a «{$item['valor']}».");
            }
        }
        unset($item);
        $this->assertUnique($cats['CAT-013']['items'], 'CAT-013');
    }

    private function assertUnique(array $items, string $cat): void
    {
        $keys = array_map(fn ($i) => $i['departamento'].'/'.$i['codigo'], $items);
        if (count($keys) !== count(array_unique($keys))) {
            throw new RuntimeException("$cat: códigos duplicados dentro de un departamento.");
        }
    }

    public static function norm(string $s): string
    {
        $s = strtr(mb_strtoupper(trim($s)), ['Á' => 'A', 'É' => 'E', 'Í' => 'I', 'Ó' => 'O', 'Ú' => 'U', 'Ü' => 'U']);

        return preg_replace('/\s+/', ' ', $s);
    }

    /** @return list<array<string,string>> rows keyed by column letter */
    private function rows(string $xlsx): array
    {
        return \App\Support\Xlsx::filas($xlsx);
    }
}
