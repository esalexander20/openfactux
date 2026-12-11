<?php

namespace App\Models;

use MongoDB\Laravel\Eloquent\Model;

/**
 * A contingency of one punto de venta: while ACTIVA its documents are signed offline (tipoModelo/tipoOperacion 2) and
 * kept; CERRADA = the failure ended, the event must go to Hacienda (24 h); EVENTO_ACEPTADO = the event has a seal, the
 * documents must go (72 h); COMPLETADA = every document has an answer (or there was nothing to report).
 */
class Contingencia extends Model
{
    public const ACTIVA = 'ACTIVA';
    public const CERRADA = 'CERRADA';
    public const EVENTO_ACEPTADO = 'EVENTO_ACEPTADO';
    public const COMPLETADA = 'COMPLETADA';

    protected $connection = 'mongodb';
    protected $collection = 'contingencias';

    protected $fillable = [
        'company_id', 'sucursal_id', 'punto_venta_id', 'user_id', 'ambiente', 'tipo', 'motivo', 'inicio', 'fin',
        'estado', 'simulado', 'evento', 'lotes',
    ];

    protected $casts = ['inicio' => 'datetime', 'fin' => 'datetime', 'tipo' => 'integer', 'simulado' => 'boolean'];

    public static function activa(string $companyId, string $puntoVentaId): ?self
    {
        return self::where('company_id', $companyId)->where('punto_venta_id', $puntoVentaId)->where('estado', self::ACTIVA)->first();
    }

    public function documentos()
    {
        return MhDteReception::where('company_id', $this->company_id)->where('contingencia_id', (string) $this->getKey())->orderBy('created_at');
    }
}
