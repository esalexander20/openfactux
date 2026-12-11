<?php

namespace App\Models;

use MongoDB\BSON\ObjectId;
use MongoDB\BSON\UTCDateTime;
use MongoDB\Laravel\Eloquent\Model;

/**
 * Quote (cotización): BORRADOR → POR_APROBAR → APROBADA → ENVIADA (frozen: hashed + sealed with the company's
 * certificate) → ACEPTADA (client signed) → FACTURADA (sum of linked invoices reached the total).
 * Side exits: RECHAZADA, ANULADA, REEMPLAZADA (a new version). VENCIDA is computed from valida_hasta, never stored.
 * Once sent, the content never changes; a change is a new version.
 */
class Cotizacion extends Model
{
    protected $connection = 'mongodb';
    protected $table = 'cotizaciones'; // laravel-mongodb 5 ignores $collection

    const BORRADOR = 'BORRADOR';
    const POR_APROBAR = 'POR_APROBAR';
    const APROBADA = 'APROBADA';
    const ENVIADA = 'ENVIADA';
    const ACEPTADA = 'ACEPTADA';
    const FACTURADA = 'FACTURADA';
    const RECHAZADA = 'RECHAZADA';
    const ANULADA = 'ANULADA';
    const REEMPLAZADA = 'REEMPLAZADA';
    const EDITABLES = [self::BORRADOR, self::POR_APROBAR];

    protected $fillable = ['cliente_id', 'cliente', 'titulo', 'alcance', 'items', 'condiciones', 'valida_hasta'];

    protected $hidden = ['token_hash']; // the raw link token is never stored; even its hash stays inside

    /** Totals of the quoted items (prices without IVA; IVA 13%, 0% for a client abroad: Factura de exportación). */
    public static function calcularTotales(array $items, bool $exportacion = false): array
    {
        $r2 = fn ($n) => round($n + 0.0000001, 2);
        $subtotal = $r2(array_sum(array_map(fn ($i) => (float) $i['cantidad'] * (float) $i['precioUni'] - (float) ($i['montoDescu'] ?? 0), $items)));
        $iva = $exportacion ? 0.0 : $r2($subtotal * 0.13);

        return ['subtotal' => $subtotal, 'iva' => $iva, 'total' => $r2($subtotal + $iva)];
    }

    /** ENVIADA past its date can no longer be accepted. */
    public function vencida(): bool
    {
        return $this->estado === self::ENVIADA && $this->valida_hasta && now('America/El_Salvador')->format('Y-m-d') > $this->valida_hasta;
    }

    public function estadoVisible(): string
    {
        return $this->vencida() ? 'VENCIDA' : (string) $this->estado;
    }

    /** Invoiced so far, WITHOUT IVA: what counts against the quote's subtotal, so Factura, CCF and Exportación (no IVA) all add up alike. */
    public function facturado(): float
    {
        return round(array_sum(array_map(fn ($f) => (float) ($f['base'] ?? $f['monto'] ?? 0), (array) ($this->facturas ?? []))), 2);
    }

    public function pendiente(): float
    {
        return round(max(0, (float) ($this->totales['subtotal'] ?? 0) - $this->facturado()), 2);
    }

    /** Invoice types a quote turns into: Factura, CCF or Factura de exportación (free of IVA). */
    const TIPOS_FACTURA = ['01', '03', '11'];

    /** Rounding margin: a Factura 01 carries IVA inside its prices, so its base can differ by a cent or two per invoice. */
    const MARGEN = 0.05;

    /** Amount without IVA of an invoice's resumen: total of the operation minus IVA (01: totalIva; 03: tributo 20; 11 has none). */
    public static function baseSinIva(array $resumen): float
    {
        $iva = (float) ($resumen['totalIva'] ?? 0);
        foreach ((array) ($resumen['tributos'] ?? []) as $t) {
            if (($t['codigo'] ?? null) === '20') {
                $iva += (float) ($t['valor'] ?? 0);
            }
        }

        return round((float) ($resumen['montoTotalOperacion'] ?? 0) - $iva, 2);
    }

    /** Why this invoice cannot be linked to this quote (null = it can). $base = amount without IVA (baseSinIva). */
    public function noFacturable(string $tipo, float $base): ?string
    {
        return match (true) {
            $this->estado !== self::ACEPTADA => 'Solo se facturan cotizaciones aceptadas por el cliente (esta está '.$this->estadoVisible().').',
            ! in_array($tipo, self::TIPOS_FACTURA, true) => 'Una cotización se factura con Factura, Crédito Fiscal o Factura de exportación.',
            $base <= 0 => 'La factura no tiene monto.',
            $this->facturado() + $base > (float) $this->totales['subtotal'] + self::MARGEN => sprintf('El monto sin IVA ($%s) supera lo pendiente de la cotización ($%s sin IVA).',
                number_format($base, 2), number_format($this->pendiente(), 2)),
            default => null,
        };
    }

    /**
     * Links a valid invoice, with the amounts read from the stored document (not the request). Atomic: it is linked only
     * if the quote is still ACEPTADA and the invoiced sum stays within the subtotal, so a quote annulled or invoiced in
     * parallel meanwhile is never overrun. Returns false when it could not be linked (the invoice itself stays valid).
     */
    public function registrarFactura(MhDteReception $r): bool
    {
        $resumen = (array) (((array) $r->dte_json)['resumen'] ?? []);
        $base = self::baseSinIva($resumen);
        $factura = ['codigo_generacion' => $r->codigo_generacion, 'numero_control' => $r->numero_control, 'tipo_dte' => $r->tipo_dte,
            'monto' => round((float) ($resumen['montoTotalOperacion'] ?? 0), 2), 'base' => $base, 'fecha' => now()->toIso8601String()];
        $limite = (float) $this->totales['subtotal'] + self::MARGEN;
        $hecho = $this->coleccion()->updateOne(
            ['_id' => $this->oid(), 'estado' => self::ACEPTADA, '$expr' => ['$lte' => [['$add' => [['$sum' => '$facturas.base'], $base]], $limite]]],
            ['$push' => ['facturas' => $factura], '$set' => ['updated_at' => new UTCDateTime()]],
        )->getModifiedCount() === 1;
        $this->refresh();
        if ($hecho && $this->facturado() >= (float) $this->totales['subtotal'] - self::MARGEN) {
            $this->coleccion()->updateOne(['_id' => $this->oid(), 'estado' => self::ACEPTADA], ['$set' => ['estado' => self::FACTURADA]]);
            $this->refresh();
        }

        return $hecho;
    }

    /** An invoice of this quote was invalidated (or rejected): it no longer counts. */
    public function quitarFactura(string $codigoGeneracion): void
    {
        $this->pull('facturas', ['codigo_generacion' => $codigoGeneracion]);
        $this->refresh();
        if ($this->estado === self::FACTURADA && $this->facturado() < (float) $this->totales['subtotal'] - self::MARGEN) {
            $this->coleccion()->updateOne(['_id' => $this->oid(), 'estado' => self::FACTURADA], ['$set' => ['estado' => self::ACEPTADA]]);
            $this->refresh();
        }
    }

    /**
     * Compare-and-set: applies $set/$unset only if nobody changed the quote since it was read (same estado and same
     * number of invoices). Two clicks, or the company acting while the client answers through the link: only one wins.
     */
    public function cambiarSi(array $set, array $unset = []): bool
    {
        $n = count((array) ($this->getOriginal('facturas') ?? []));
        $filtro = ['_id' => $this->oid(), 'estado' => $this->getOriginal('estado')] + ($n ? ['facturas' => ['$size' => $n]] : ['facturas.0' => ['$exists' => false]]);
        $update = ['$set' => $set + ['updated_at' => new UTCDateTime()]] + ($unset ? ['$unset' => array_fill_keys($unset, '')] : []);
        if ($this->coleccion()->updateOne($filtro, $update)->getModifiedCount() !== 1) {
            return false;
        }
        $this->refresh();

        return true;
    }

    private function coleccion()
    {
        return $this->getConnection()->getCollection($this->getTable());
    }

    private function oid(): ObjectId
    {
        return new ObjectId((string) $this->getKey());
    }

    /** What is hashed and sealed when sending: everything the client agrees to, nothing internal. */
    public function contenidoParaSellar(Company $c): array
    {
        return [
            'numero' => $this->numero, 'version' => (int) $this->version,
            'emisor' => ['nombre' => $c->nombre, 'nombreComercial' => $c->nombreComercial, 'nit' => $c->nit, 'nrc' => $c->nrc, 'correo' => $c->correo, 'telefono' => $c->telefono],
            'cliente' => (array) $this->cliente, 'titulo' => $this->titulo, 'alcance' => $this->alcance,
            'items' => array_values((array) $this->items), 'condiciones' => $this->condiciones,
            'totales' => (array) $this->totales, 'valida_hasta' => $this->valida_hasta, 'moneda' => 'USD',
            'emitida' => now('America/El_Salvador')->toIso8601String(),
        ];
    }

    public static function hash(array $contenido): string
    {
        return hash('sha256', json_encode($contenido, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION));
    }
}
