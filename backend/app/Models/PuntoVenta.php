<?php

namespace App\Models;

use MongoDB\BSON\ObjectId;
use MongoDB\Laravel\Eloquent\Model;
use MongoDB\Operation\FindOneAndUpdate;

class PuntoVenta extends Model
{
    protected $connection = 'mongodb';
    protected $collection = 'puntos_venta';

    protected $fillable = ['nombre', 'sucursal_id', 'codPuntoVentaMH', 'codPuntoVenta', 'activo'];

    protected $casts = ['activo' => 'boolean'];

    /** Counters before per-ambiente/per-year numbering were shared by every ambiente and all from this year. */
    private const LEGACY_YEAR = 2026;

    /**
     * Counter key: Hacienda restarts numbering every year per tipoDte and establecimiento/punto de venta;
     * each ambiente (00 pruebas, 01 producción, 11 local) keeps its own so tests never move production numbers.
     */
    public static function claveCorrelativo(string $ambiente, int $anio, string $tipoDte): string
    {
        return "$ambiente-$anio-$tipoDte";
    }

    /**
     * Atomically reserve the next correlativo for a DTE type on this POS, ambiente and year (of fecEmi).
     * ponytail: a number is consumed even if Hacienda rejects the DTE (gaps are allowed, duplicates are not).
     */
    public function nextCorrelativo(string $tipoDte, string $ambiente, int $anio): int
    {
        $col = $this->getConnection()->getCollection($this->getTable());
        $id = new ObjectId((string) $this->getKey());
        $k = 'correlativos.'.self::claveCorrelativo($ambiente, $anio, $tipoDte);

        // First number of this ambiente/year: create the counter once (the $exists filter makes concurrent inits safe).
        // Ambiente 00 in 2026 continues the old shared counter so no number already sent to Hacienda repeats.
        $legacy = $ambiente === '00' && $anio === self::LEGACY_YEAR ? (int) ($this->fresh()?->correlativos[$tipoDte] ?? 0) : 0;
        $col->updateOne(['_id' => $id, $k => ['$exists' => false]], ['$set' => [$k => $legacy]]);

        $doc = $col->findOneAndUpdate(
            ['_id' => $id],
            ['$inc' => [$k => 1]],
            ['returnDocument' => FindOneAndUpdate::RETURN_DOCUMENT_AFTER],
        );

        return (int) $doc['correlativos'][self::claveCorrelativo($ambiente, $anio, $tipoDte)];
    }

    /**
     * Return a reserved number when nothing was signed or sent (e.g. firmador refused).
     * Atomic and conditional: only if it is still the latest number, so concurrent emissions never collide.
     */
    public function releaseCorrelativo(string $tipoDte, string $ambiente, int $anio, int $numero): void
    {
        $k = 'correlativos.'.self::claveCorrelativo($ambiente, $anio, $tipoDte);
        $this->getConnection()->getCollection($this->getTable())->updateOne(
            ['_id' => new ObjectId((string) $this->getKey()), $k => $numero],
            ['$inc' => [$k => -1]],
        );
    }
}
