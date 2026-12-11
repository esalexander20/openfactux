<?php

namespace App\Services;

use App\Models\Company;
use App\Models\Item;
use App\Models\MhDteReception;
use App\Models\MovimientoInventario;
use MongoDB\BSON\ObjectId;
use MongoDB\Operation\FindOneAndUpdate;

/**
 * Stock per sucursal (optional module `modo_inventario`). Sales link to items by `cuerpoDocumento[].codigo`.
 * Stock may go negative: the sale is already a legal document, so it is recorded and shown in red, never blocked.
 */
class Inventario
{
    /** Sales that take goods out; notas and 14 do not move stock (use manual movements). */
    const VENTAS = ['01', '03', '11'];
    const VALIDOS = ['PROCESADO', 'CONTINGENCIA', 'ENVIADO_LOTE'];

    /** Atomic change of one item's stock in one sucursal + its kardex entry. Returns the new saldo. */
    public static function mover(Item $item, string $sucursalId, float $cantidad, string $tipo, string $motivo, ?array $ref = null, ?string $usuario = null): float
    {
        $doc = $item->getConnection()->getCollection($item->getTable())->findOneAndUpdate(
            ['_id' => new ObjectId((string) $item->getKey())],
            ['$inc' => ["stock.$sucursalId" => $cantidad]],
            ['returnDocument' => FindOneAndUpdate::RETURN_DOCUMENT_AFTER],
        );
        $saldo = round((float) ($doc['stock'][$sucursalId] ?? 0), 4);
        MovimientoInventario::create([
            'company_id' => (string) $item->company_id, 'item_id' => (string) $item->getKey(), 'sucursal_id' => $sucursalId,
            'tipo' => $tipo, 'cantidad' => $cantidad, 'saldo' => $saldo, 'motivo' => $motivo, 'ref' => $ref, 'usuario' => $usuario,
        ]);

        return $saldo;
    }

    /** Takes the sold goods out of the emitting sucursal, once per document. */
    public static function aplicarVenta(MhDteReception $r, ?string $usuario = null): void
    {
        if (! in_array($r->tipo_dte, self::VENTAS, true) || ! in_array($r->estado, self::VALIDOS, true)
            || ! Company::find($r->company_id)?->modo_inventario || ! self::reclamar($r, 'inventario.aplicado')) {
            return;
        }
        $lineas = [];
        foreach ((array) (($r->dte_json ?? [])['cuerpoDocumento'] ?? []) as $l) {
            $item = filled($l['codigo'] ?? null) ? Item::where('company_id', $r->company_id)->where('codigo', (string) $l['codigo'])
                ->where('controla_stock', true)->where('activo', '!=', false)->first() : null;
            if ($item) {
                $cantidad = (float) $l['cantidad'];
                self::mover($item, (string) $r->sucursal_id, -$cantidad, 'venta', 'Venta', self::ref($r), $usuario);
                $lineas[] = ['item_id' => (string) $item->getKey(), 'sucursal_id' => (string) $r->sucursal_id, 'cantidad' => $cantidad];
            }
        }
        $r->getConnection()->getCollection($r->getTable())->updateOne(['_id' => new ObjectId((string) $r->getKey())], ['$set' => ['inventario.lineas' => $lineas]]);
    }

    /** Puts back exactly what aplicarVenta took (invalidated, or a contingency document Hacienda rejected), once. */
    public static function revertirVenta(MhDteReception $r, string $motivo, ?string $usuario = null): void
    {
        $r = $r->fresh();
        if (! ($r->inventario['aplicado'] ?? false) || ! self::reclamar($r, 'inventario.revertido')) {
            return;
        }
        foreach ((array) ($r->inventario['lineas'] ?? []) as $l) {
            if ($item = Item::find($l['item_id'])) {
                self::mover($item, $l['sucursal_id'], (float) $l['cantidad'], 'anulacion', $motivo, self::ref($r), $usuario);
            }
        }
    }

    /** Sets a flag only if it was not set yet: concurrent or repeated calls run the stock change once. */
    private static function reclamar(MhDteReception $r, string $flag): bool
    {
        return $r->getConnection()->getCollection($r->getTable())->updateOne(
            ['_id' => new ObjectId((string) $r->getKey()), $flag => ['$ne' => true]], ['$set' => [$flag => true]],
        )->getModifiedCount() === 1;
    }

    private static function ref(MhDteReception $r): array
    {
        return ['codigo_generacion' => $r->codigo_generacion, 'numero_control' => $r->numero_control];
    }
}
