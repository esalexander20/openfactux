<?php

namespace App\Models;

use MongoDB\Laravel\Eloquent\Model;

/** Events sent to Hacienda about an existing DTE (for now: invalidación). */
class DteEvento extends Model
{
    protected $connection = 'mongodb';
    protected $collection = 'dte_eventos';

    protected $fillable = [
        'company_id', 'user_id', 'tipo', 'ambiente', 'id_envio', 'codigo_generacion', 'documento_codigo', 'tipo_dte',
        'evento_json', 'signed', 'estado', 'sello_recibido', 'fh_procesamiento', 'codigo_msg', 'descripcion_msg',
        'observaciones', 'status_code', 'simulado',
    ];

    protected $hidden = ['signed'];

    protected $casts = ['evento_json' => 'array', 'observaciones' => 'array', 'fh_procesamiento' => 'datetime'];
}
