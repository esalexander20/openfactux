<?php

namespace App\Services\Dte;

use App\Models\MhDteReception;

/**
 * Rules Hacienda enforces beyond the JSON schema (HACIENDA_INTEGRATION.md §6.5).
 * Money is compared with a 0.01 tolerance.
 */
class BusinessRules
{
    /** @return list<array{path:string,message:string}> */
    public function errors(string $tipo, array $dte, string $companyId): array
    {
        $e = [];
        $items = $dte['cuerpoDocumento'] ?? [];
        $r = $dte['resumen'] ?? [];
        $add = function (string $path, string $msg) use (&$e) { $e[] = ['path' => $path, 'message' => $msg]; };
        $sum = fn (string $k) => array_sum(array_map(fn ($i) => (float) ($i[$k] ?? 0), $items));
        $neq = fn ($a, $b) => abs((float) $a - (float) $b) > 0.01;

        if (! is_array($items) || ! $items) {
            $add('/cuerpoDocumento', 'Debe incluir al menos un ítem.');

            return $e;
        }

        if (in_array($tipo, ['01', '03', '05', '06', '11'], true) && $neq($r['totalGravada'] ?? 0, $sum('ventaGravada'))) {
            $add('/resumen/totalGravada', 'No coincide con la suma de ventaGravada de los ítems.');
        }

        $iva = 0.0;
        foreach ((array) ($r['tributos'] ?? []) as $t) {
            if (($t['codigo'] ?? null) === '20') {
                $iva = (float) $t['valor'];
            }
        }

        switch ($tipo) {
            case '01': // precios con IVA incluido
                foreach ($items as $i => $it) {
                    if ($neq($it['ivaItem'] ?? 0, round(((float) ($it['ventaGravada'] ?? 0)) / 1.13 * 0.13, 2))) {
                        $add("/cuerpoDocumento/$i/ivaItem", 'Debe ser ventaGravada / 1.13 × 0.13.');
                    }
                }
                if ($neq($r['totalIva'] ?? 0, $sum('ivaItem'))) {
                    $add('/resumen/totalIva', 'Debe ser la suma de ivaItem.');
                }
                if (($r['tributos'] ?? null) !== null) {
                    $add('/resumen/tributos', 'En Factura debe ser null (el IVA va en totalIva).');
                }
                if ($neq($r['totalPagar'] ?? 0, (float) ($r['montoTotalOperacion'] ?? 0) - (float) ($r['ivaRete'] ?? 0))) {
                    $add('/resumen/totalPagar', 'Debe ser montoTotalOperacion − ivaRete.');
                }
                break;

            case '03': // precios sin IVA, IVA 13% sobre lo gravado
                foreach ($items as $i => $it) {
                    if ((float) ($it['ventaGravada'] ?? 0) > 0 && ($it['tributos'] ?? null) !== ['20']) {
                        $add("/cuerpoDocumento/$i/tributos", 'Ítem gravado debe llevar tributos ["20"].');
                    }
                }
                if ($neq($iva, round((float) ($r['totalGravada'] ?? 0) * 0.13, 2))) {
                    $add('/resumen/tributos', 'IVA (código 20) debe ser 13% de totalGravada.');
                }
                if ($neq($r['montoTotalOperacion'] ?? 0, (float) ($r['subTotal'] ?? 0) + $iva + (float) ($r['ivaPerci'] ?? 0))) {
                    $add('/resumen/montoTotalOperacion', 'Debe ser subTotal + IVA + ivaPerci.');
                }
                if ($neq($r['totalPagar'] ?? 0, (float) ($r['montoTotalOperacion'] ?? 0) - (float) ($r['ivaRete'] ?? 0))) {
                    $add('/resumen/totalPagar', 'Debe ser montoTotalOperacion − ivaRete.');
                }
                break;

            case '05':
            case '06':
                $rel = $dte['documentoRelacionado'][0]['numeroDocumento'] ?? null;
                if (! $rel) {
                    $add('/documentoRelacionado', 'Las notas requieren el CCF relacionado.');
                    break;
                }
                foreach ($items as $i => $it) {
                    if (($it['numeroDocumento'] ?? null) !== $rel) {
                        $add("/cuerpoDocumento/$i/numeroDocumento", 'Debe ser igual al documento relacionado.');
                    }
                }
                if ($neq($r['totalIva'] ?? 0, 0)) {
                    $add('/resumen/totalIva', 'En notas debe ser 0 (el IVA va en tributos).');
                }
                $sellado = MhDteReception::where('company_id', $companyId)->where('codigo_generacion', $rel)
                    ->where('estado', 'PROCESADO')->exists();
                if (! $sellado) {
                    $add('/documentoRelacionado/0/numeroDocumento', 'El documento relacionado no existe en esta empresa o no tiene sello de Hacienda.');
                }
                break;

            case '11':
                foreach ($items as $i => $it) {
                    if (($it['tributos'] ?? null) !== ['C3']) {
                        $add("/cuerpoDocumento/$i/tributos", 'Exportación: cada ítem debe llevar tributos ["C3"].');
                    }
                }
                break;
        }

        $e = [...$e, ...$this->catalogErrors($tipo, $dte)];

        if (in_array($tipo, ['01', '03', '11', '14'], true) && is_array($r['pagos'] ?? null)) {
            $pagos = array_sum(array_map(fn ($p) => (float) ($p['montoPago'] ?? 0), $r['pagos']));
            if ($neq($pagos, $r['totalPagar'] ?? 0)) {
                $add('/resumen/pagos', 'La suma de montoPago debe ser igual a totalPagar.');
            }
        }

        return $e;
    }

    /** Codes must exist in Hacienda's catalogs (resources/hacienda/catalogos.json). */
    private function catalogErrors(string $tipo, array $dte): array
    {
        $e = [];
        $check = function (string $cat, mixed $code, string $path) use (&$e) {
            if ($code !== null && ! Catalogos::has($cat, $code)) {
                $e[] = ['path' => $path, 'message' => "Código «{$code}» no existe en $cat."];
            }
        };

        foreach (['emisor', 'receptor'] as $blk) {
            $b = $dte[$blk] ?? null;
            if (! is_array($b)) {
                continue;
            }
            $e = [...$e, ...Catalogos::direccionErrors($b['direccion'] ?? null, "/$blk/direccion")];
            $check('CAT-019', $b['codActividad'] ?? null, "/$blk/codActividad");
            if ($blk === 'receptor') {
                $check('CAT-022', $b['tipoDocumento'] ?? null, '/receptor/tipoDocumento');
                $check('CAT-020', $b['codPais'] ?? null, '/receptor/codPais');
            }
        }
        foreach ((array) ($dte['cuerpoDocumento'] ?? []) as $i => $it) {
            $check('CAT-014', $it['uniMedida'] ?? null, "/cuerpoDocumento/$i/uniMedida");
            $check('CAT-011', $it['tipoItem'] ?? null, "/cuerpoDocumento/$i/tipoItem");
        }
        foreach ((array) ($dte['resumen']['pagos'] ?? []) as $i => $p) {
            $check('CAT-017', $p['codigo'] ?? null, "/resumen/pagos/$i/codigo");
        }

        return $e;
    }
}
