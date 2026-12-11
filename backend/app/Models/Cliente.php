<?php

namespace App\Models;

use MongoDB\Laravel\Eloquent\Model;

class Cliente extends Model
{
    protected $connection = 'mongodb';
    protected $collection = 'clientes';

    protected $fillable = [
        'tipo', 'tipoDocumento', 'numDocumento', 'nit', 'nrc', 'nombre', 'nombreComercial',
        'codActividad', 'descActividad', 'direccion', 'telefono', 'correo', 'gran_contribuyente', 'activo',
    ];

    protected $casts = ['gran_contribuyente' => 'boolean', 'activo' => 'boolean', 'ultimo_uso' => 'datetime', 'usos' => 'integer'];
}
