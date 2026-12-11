<?php

namespace App\Models;

use MongoDB\Laravel\Eloquent\Model;

/**
 * Cash register shift (turno de caja) of one punto de venta: opened with the starting cash, closed with the
 * counted cash. Sales are the valid documents emitted on that punto de venta while it was open. Closing stores a
 * fixed `corte` (what a later invalidation must not rewrite).
 */
class Turno extends Model
{
    protected $connection = 'mongodb';
    protected $table = 'turnos'; // laravel-mongodb 5 ignores $collection

    const ABIERTO = 'ABIERTO';
    const CERRADO = 'CERRADO';
    /** Sales (money in) and purchases to sujetos excluidos (money out); notas are informative only. */
    const VENTAS = ['01', '03', '11'];
    const COMPRAS = ['14'];
    const VALIDOS = ['PROCESADO', 'CONTINGENCIA', 'ENVIADO_LOTE'];

    protected $fillable = [
        'company_id', 'sucursal_id', 'punto_venta_id', 'estado', 'abierto_por', 'abierto_en', 'monto_inicial',
        'movimientos', 'cerrado_por', 'cerrado_en', 'efectivo_contado', 'observaciones', 'corte',
    ];

    protected $casts = ['abierto_en' => 'datetime', 'cerrado_en' => 'datetime', 'monto_inicial' => 'float', 'efectivo_contado' => 'float'];

    public static function abierto(string $companyId, string $puntoVentaId): ?self
    {
        return static::where('company_id', $companyId)->where('punto_venta_id', $puntoVentaId)->where('estado', self::ABIERTO)->first();
    }

    /** Documents emitted on this punto de venta during the shift. */
    public function documentos()
    {
        return MhDteReception::where('company_id', $this->company_id)->where('punto_venta_id', $this->punto_venta_id)
            ->where('created_at', '>=', $this->abierto_en)
            ->when($this->cerrado_en, fn ($q, $fin) => $q->where('created_at', '<=', $fin))
            ->orderBy('created_at');
    }

    /**
     * Totals by payment method (CAT-017 code; "credito" when the document has no pagos), cash movements and
     * expected cash = inicial + sales in cash (01) + entradas − salidas − purchases paid in cash.
     */
    public function calcular(): array
    {
        $r2 = fn ($n) => round((float) $n + 0.0000001, 2);
        $suma = ['ventas' => [], 'compras' => []];
        $docs = [];
        foreach ($this->documentos()->get(['codigo_generacion', 'numero_control', 'tipo_dte', 'estado', 'invalidado', 'dte_json', 'created_at']) as $d) {
            $resumen = (array) (($d->dte_json ?? [])['resumen'] ?? []);
            $total = (float) ($resumen['totalPagar'] ?? $resumen['totalCompra'] ?? 0);
            $cuenta = in_array($d->estado, self::VALIDOS, true) && ! $d->invalidado;
            $pagos = array_values(array_filter((array) ($resumen['pagos'] ?? [])));
            $docs[] = ['codigo_generacion' => $d->codigo_generacion, 'numero_control' => $d->numero_control, 'tipo_dte' => $d->tipo_dte,
                'estado' => $d->invalidado ? 'INVALIDADO' : $d->estado, 'total' => $r2($total), 'cuenta' => $cuenta,
                'pago' => $pagos[0]['codigo'] ?? null, 'fecha' => $d->created_at?->toIso8601String()];

            $grupo = in_array($d->tipo_dte, self::VENTAS, true) ? 'ventas' : (in_array($d->tipo_dte, self::COMPRAS, true) ? 'compras' : null);
            if (! $cuenta || ! $grupo) {
                continue;
            }
            foreach ($pagos ?: [['codigo' => 'credito', 'montoPago' => $total]] as $p) {
                $codigo = (string) ($p['codigo'] ?? 'credito');
                $suma[$grupo][$codigo] = ($suma[$grupo][$codigo] ?? 0) + (float) ($p['montoPago'] ?? 0);
            }
        }
        $mov = collect((array) ($this->movimientos ?? []));
        $entradas = $r2($mov->where('tipo', 'entrada')->sum('monto'));
        $salidas = $r2($mov->where('tipo', 'salida')->sum('monto'));
        $ventas = array_map($r2, $suma['ventas']);
        $compras = array_map($r2, $suma['compras']);

        return [
            'ventas_por_pago' => (object) $ventas, 'total_ventas' => $r2(array_sum($ventas)),
            'compras_por_pago' => (object) $compras, 'total_compras' => $r2(array_sum($compras)),
            'monto_inicial' => $r2($this->monto_inicial), 'entradas' => $entradas, 'salidas' => $salidas,
            'efectivo_esperado' => $r2((float) $this->monto_inicial + ($ventas['01'] ?? 0) + $entradas - $salidas - ($compras['01'] ?? 0)),
            'documentos' => count(array_filter($docs, fn ($d) => $d['cuenta'])),
            'invalidados' => count(array_filter($docs, fn ($d) => $d['estado'] === 'INVALIDADO')),
            'detalle' => $docs,
        ];
    }
}
