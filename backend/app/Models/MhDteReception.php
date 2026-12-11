<?php

namespace App\Models;

use MongoDB\Laravel\Eloquent\Model;

class MhDteReception extends Model
{
    protected $connection = 'mongodb';
    protected $collection = 'mh_dte_receptions';
    protected $primaryKey = '_id';
    
    protected $fillable = [
        'user',
        'ambiente',
        'id_envio',
        'version',
        'codigo_generacion',
        'numero_control',
        'tipo_dte',
        'signed_dte',
        'estado',
        'fh_procesamiento',
        'sello_recepcion',
        'observaciones',
        'response_body',
        'status_code',
        'sello_recibido',
        'codigo_msg',
        'descripcion_msg',
        'dte_json',
        'company_id',
        'sucursal_id',
        'punto_venta_id',
        'user_id',
    ];

    protected $casts = [
        'response_body' => 'array',
        'observaciones' => 'array',
        'fh_procesamiento' => 'datetime',
        'created_at' => 'datetime',
        'updated_at' => 'datetime'
    ];

    /** States whose document the client can receive (contingency ones still without sello). */
    public const ENTREGABLE = ['PROCESADO', 'CONTINGENCIA', 'ENVIADO_LOTE'];

    /**
     * The JSON file the receptor gets, same shape as real Hacienda deliveries: the signed DTE plus
     * firmaElectronica (the JWS) and selloRecibido. Null when there is nothing valid to deliver.
     */
    public function jsonReceptor(): ?array
    {
        if (! is_string($this->signed_dte) || ! in_array($this->estado, self::ENTREGABLE, true) || $this->invalidado) {
            return null;
        }
        $p = explode('.', $this->signed_dte);
        $doc = count($p) === 3 ? json_decode(base64_decode(strtr($p[1], '-_', '+/')), true) : null; // exactly what was signed
        $doc = isset($doc['identificacion']) ? $doc : $this->dte_json;

        return is_array($doc) ? $doc + ['firmaElectronica' => $this->signed_dte, 'selloRecibido' => $this->sello_recibido] : null;
    }

    /**
     * Check if DTE was accepted by MH
     */
    public function isAccepted()
    {
        return $this->estado === 'ACEPTADO';
    }

    /**
     * Check if DTE was rejected by MH
     */
    public function isRejected()
    {
        return $this->estado === 'RECHAZADO';
    }

    /**
     * Get DTEs by user
     */
    public static function getByUser($user)
    {
        return self::where('user', $user)
                   ->orderBy('created_at', 'desc')
                   ->get();
    }

    /**
     * Get DTE by codigo de generacion
     */
    public static function getByCodigoGeneracion($codigoGeneracion)
    {
        return self::where('codigo_generacion', $codigoGeneracion)->first();
    }
}
